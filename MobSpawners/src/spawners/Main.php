<?php

namespace spawners;

use spawners\events\Events;
use spawners\commands\SpawnerCommand;
use spawners\entity\SpawnerDrop;
use spawners\entity\SpawnerText;
use spawners\scheduler\Timer;
use spawners\scheduler\UpdateText;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\utils\Config;
use Zeketsu\ZEconomy\EconomyAPI as ZEconomyAPI;

class Main extends PluginBase {

    public $spawners;
    public $invs   = [];
    public $inv    = [];
    public $add    = [];
    public $remove = [];
    public $economy;
    public $economyType;

    // ---------------------------------------------------------------
    // In-memory spawner cache
    // ---------------------------------------------------------------

    /** @var array<string, array>  posKey => spawner data */
    private $spawnerCache = [];

    /** @var array<string, string>  posKey => ownerName */
    private $ownerIndex = [];

    /** @var array<string, array<string, true>>  owner => [posKey => true] */
    private $playerIndex = [];

    /** @var array<string, Config>  lazy-loaded per-player Config objects */
    private $playerConfigs = [];

    // ---------------------------------------------------------------
    // SpawnerText entity position index
    // ---------------------------------------------------------------
    /** @var array<string, SpawnerText> */
    public $textEntities = [];

    // ---------------------------------------------------------------
    // GUI click cooldown
    // ---------------------------------------------------------------
    /** @var array<string, float> */
    public $clickCooldown = [];

    // ---------------------------------------------------------------
    // Tier system
    // ---------------------------------------------------------------

    // Drop-speed multipliers per tier. Overridable in config.yml (tier-multipliers).
    public static $tierMultipliers = [
        1 => 1,
        2 => 1.5,
        3 => 2,
        4 => 3,
        5 => 4,
    ];

    public static $tierNames = [
        1 => "§7[Tier I]",
        2 => "§a[Tier II]",
        3 => "§b[Tier III]",
        4 => "§d[Tier IV]",
        5 => "§6[Tier V]",
    ];

    // ---------------------------------------------------------------
    // Enable
    // ---------------------------------------------------------------

    public function onEnable() {
        @mkdir($this->getDataFolder());
        @mkdir($this->getDataFolder() . "players/");
        $this->saveDefaultConfig();

        $this->spawners = new Config($this->getDataFolder() . "spawners.yml", Config::YAML, self::defaultTypes());

        // Tier speed multipliers from config (falls back to the built-in values)
        $cfgMult = $this->getConfig()->get("tier-multipliers", []);
        if (is_array($cfgMult)) {
            foreach (self::$tierMultipliers as $t => $v) {
                if (isset($cfgMult[$t]) && is_numeric($cfgMult[$t]) && $cfgMult[$t] > 0) {
                    self::$tierMultipliers[$t] = $cfgMult[$t] + 0;
                }
            }
        }

        $this->migrateLegacyData();
        $this->loadAllSpawnersIntoCache();

        $pm = $this->getServer()->getPluginManager();
        if (($eco = $pm->getPlugin("ZEconomy")) !== null) {
            $this->economy     = $eco;
            $this->economyType = "ZEconomy";
            $this->getLogger()->info("Hooked into ZEconomy (gems used for upgrades).");
        } elseif (($eco = $pm->getPlugin("EconomyAPI")) !== null) {
            $this->economy     = $eco;
            $this->economyType = "EconomyAPI";
            $this->getLogger()->info("Hooked into EconomyAPI (no gem upgrade support).");
        } else {
            $this->getLogger()->error("No economy plugin found! Money features disabled.");
        }

        Entity::registerEntity(SpawnerDrop::class, true);
        Entity::registerEntity(SpawnerText::class, true);

        $pm->registerEvents(new Events($this), $this);
        $this->getServer()->getCommandMap()->register("spawners", new SpawnerCommand($this));

        $scheduler = $this->getServer()->getScheduler();
        $scheduler->scheduleRepeatingTask(new Timer($this), 20);
        // TPS FIX: UpdateText raised from 20 → 60 ticks (every 3 s).
        // Players cannot perceive a 3-second label refresh difference.
        $scheduler->scheduleRepeatingTask(new UpdateText($this), 60);
        $scheduler->scheduleDelayedTask(new class($this) extends \pocketmine\scheduler\PluginTask {
            private $main;
            public function __construct(Main $m) { parent::__construct($m); $this->main = $m; }
            public function onRun($currentTick) { $this->main->cleanupStaleData(); }
        }, 60);
    }

    public function onDisable() {
        // All writes are immediate — nothing to flush on disable.
    }

    // ---------------------------------------------------------------
    // Cache bootstrap
    // ---------------------------------------------------------------

    private function loadAllSpawnersIntoCache() {
        $dir = $this->getDataFolder() . "players/";
        if (!is_dir($dir)) return;

        foreach (scandir($dir) as $file) {
            if (substr($file, -4) !== ".yml") continue;
            $owner = strtolower(substr($file, 0, -4));
            $cfg   = $this->getPlayerConfig($owner);
            foreach ($cfg->getAll() as $posKey => $data) {
                // Backfill "world" field for entries that pre-date it
                if (!isset($data["world"])) {
                    $parts = explode(":", $posKey);
                    $data["world"] = count($parts) >= 4 ? $parts[3] : "world";
                }
                $this->spawnerCache[$posKey]        = $data;
                $this->ownerIndex[$posKey]          = $owner;
                $this->playerIndex[$owner][$posKey] = true;
            }
        }

        $this->getLogger()->info("[MobSpawners] Cached " . count($this->spawnerCache) . " spawner(s).");
    }

    // ---------------------------------------------------------------
    // SpawnerText entity index helpers
    // ---------------------------------------------------------------

    private function textIndexKey($world, $x, $y, $z) {
        return $world . ":" . $x . ":" . $y . ":" . $z;
    }

    public function registerTextEntity(SpawnerText $entity, $world, $x, $y, $z) {
        $this->textEntities[$this->textIndexKey($world, $x, $y, $z)] = $entity;
    }

    public function unregisterTextEntity($world, $x, $y, $z) {
        unset($this->textEntities[$this->textIndexKey($world, $x, $y, $z)]);
    }

    public function getTextEntityAt($world, $x, $y, $z) {
        return $this->textEntities[$this->textIndexKey($world, $x, $y, $z)] ?? null;
    }

    // ---------------------------------------------------------------
    // Dirty / flush helpers
    // ---------------------------------------------------------------

    // No-op kept for compatibility with any external callers
    public function markDirty($posKey) {}
    public function flushAllDirty() {}

    // ---------------------------------------------------------------
    // Per-player Config objects (lazy)
    // ---------------------------------------------------------------

    public function getPlayerConfig($playerName) {
        $key = strtolower($playerName);
        if (!isset($this->playerConfigs[$key])) {
            $path = $this->getDataFolder() . "players/" . $key . ".yml";
            $this->playerConfigs[$key] = new Config($path, Config::YAML, []);
        }
        return $this->playerConfigs[$key];
    }

    public function unloadPlayerConfig($playerName) {
        $key = strtolower($playerName);
        if (isset($this->playerConfigs[$key])) {
            $this->playerConfigs[$key]->save();
            unset($this->playerConfigs[$key]);
        }
    }

    // ---------------------------------------------------------------
    // Spawner CRUD  — all O(1)
    // ---------------------------------------------------------------

    public function getSpawnerByKey($posKey) {
        return $this->spawnerCache[$posKey] ?? null;
    }

    public function spawnerExists($posKey) {
        return isset($this->spawnerCache[$posKey]);
    }

    public function setSpawnerByKey($posKey, array $data) {
        $owner = strtolower($data["owner"]);

        // Store world in data so UpdateText never needs to explode() the key
        if (!isset($data["world"])) {
            $parts = explode(":", $posKey);
            $data["world"] = count($parts) >= 4 ? $parts[3] : "world";
        }

        $this->spawnerCache[$posKey]        = $data;
        $this->ownerIndex[$posKey]          = $owner;
        $this->playerIndex[$owner][$posKey] = true;

        // Write directly to Config and save immediately so no data is lost
        // on crash, restart, or reload — no dirty buffer needed.
        $cfg = $this->getPlayerConfig($owner);
        $cfg->set($posKey, $data);
        $cfg->save();
    }

    public function removeSpawnerByKey($posKey) {
        if (!isset($this->spawnerCache[$posKey])) return;

        $owner = $this->ownerIndex[$posKey] ?? null;

        unset($this->spawnerCache[$posKey]);
        unset($this->ownerIndex[$posKey]);
        if ($owner !== null) unset($this->playerIndex[$owner][$posKey]);

        // Save removal immediately so it is never lost on crash/restart.
        if ($owner !== null) {
            $cfg = $this->getPlayerConfig($owner);
            $cfg->remove($posKey);
            $cfg->save();
        }
    }

    /** Returns the full cache array — O(1), no disk I/O. */
    public function getAllSpawners() {
        return $this->spawnerCache;
    }

    public function getAllSpawnersForPlayer($playerName) {
        $owner = strtolower($playerName);
        if (!isset($this->playerIndex[$owner])) return [];

        $result = [];
        foreach ($this->playerIndex[$owner] as $posKey => $_) {
            if (isset($this->spawnerCache[$posKey])) {
                $result[$posKey] = $this->spawnerCache[$posKey];
            }
        }
        return $result;
    }

    // ---------------------------------------------------------------
    // Spot limit helpers
    // Returns number of DISTINCT spawner locations owned by player
    // (ignores stacked count — each unique x:y:z is one "spot")
    // ---------------------------------------------------------------

    public function countPlayerSpots($playerName) {
        $owner = strtolower($playerName);
        return isset($this->playerIndex[$owner]) ? count($this->playerIndex[$owner]) : 0;
    }

    /**
     * Returns the max number of distinct spots allowed for a player.
     * Configured via max-spots-per-player in config.yml.
     * Per-rank overrides follow the same pattern as rank-limits.
     */
    public function getSpotLimit($player) {
        $cfg     = $this->getConfig();
        $default = (int)$cfg->get("max-spots-per-player", 3);

        $spotLimits = $cfg->get("spot-limits", []);
        if (empty($spotLimits)) return $default;

        $groupName = null;
        $pp = $this->getServer()->getPluginManager()->getPlugin("PurePerms");
        if ($pp !== null) {
            try {
                $group = $pp->getUserDataMgr()->getGroup($player);
                if ($group !== null) $groupName = strtolower($group->getName());
            } catch (\Exception $e) {
                $this->getLogger()->warning("[MobSpawners] PurePerms lookup failed: " . $e->getMessage());
            }
        }

        if ($groupName !== null) {
            foreach ($spotLimits as $rankName => $limit) {
                if (strtolower($rankName) === $groupName) {
                    return ($limit == -1) ? 999999 : (int)$limit;
                }
            }
        }

        return $default;
    }

    // ---------------------------------------------------------------
    // Upgrade helpers
    // ---------------------------------------------------------------

    public function getUpgradeCost($currentTier) {
        $nextTier = $currentTier + 1;
        if ($nextTier > $this->getMaxTier()) return -1;
        $costs = $this->getConfig()->get("upgrade-costs", [1 => 0, 2 => 5, 3 => 15, 4 => 30, 5 => 60]);
        return isset($costs[$nextTier]) ? (int)$costs[$nextTier] : -1;
    }

    public function getMaxTier() { return 5; }

    // ---------------------------------------------------------------
    // Economy helpers
    // ---------------------------------------------------------------

    public function addMoney($player, $amount) {
        if ($this->economyType === "ZEconomy") {
            ZEconomyAPI::getInstance()->addMoney($player, $amount);
        } elseif ($this->economyType === "EconomyAPI") {
            $this->economy->addMoney($player, $amount);
        }
    }

    public function deductGems($playerName, $amount) {
        if ($this->economyType !== "ZEconomy") return false;
        $api = ZEconomyAPI::getInstance();
        if (!$api->hasEnough($playerName, "gems", $amount)) return false;
        return $api->reduceGems($playerName, $amount) !== false;
    }

    public function getGems($playerName) {
        if ($this->economyType !== "ZEconomy") return 0;
        return (int)ZEconomyAPI::getInstance()->getGems($playerName);
    }

    public function getEconomyAPI() { return $this->economy; }

    // ---------------------------------------------------------------
    // Spawner types & drops
    // ---------------------------------------------------------------

    /**
     * Built-in spawner types. interval = seconds per drop cycle for ONE Tier-I spawner.
     * Each drop: id, meta, min, max, chance (percent, default 100).
     */
    public static function defaultTypes() {
        return [
            "52:0"  => ["name" => "§6Pig Spawner", "interval" => 12, "drops" => [
                ["id" => 319, "meta" => 0, "min" => 1, "max" => 2]]],
            "52:1"  => ["name" => "§6Sheep Spawner", "interval" => 15, "drops" => [
                ["id" => 35, "meta" => 0, "min" => 1, "max" => 1]]],
            "52:2"  => ["name" => "§6Cow Spawner", "interval" => 12, "drops" => [
                ["id" => 334, "meta" => 0, "min" => 1, "max" => 2],
                ["id" => 363, "meta" => 0, "min" => 1, "max" => 2]]],
            "52:3"  => ["name" => "§6Chicken Spawner", "interval" => 10, "drops" => [
                ["id" => 288, "meta" => 0, "min" => 1, "max" => 2],
                ["id" => 365, "meta" => 0, "min" => 1, "max" => 1],
                ["id" => 344, "meta" => 0, "min" => 1, "max" => 1, "chance" => 30]]],
            "52:4"  => ["name" => "§6Squid Spawner", "interval" => 15, "drops" => [
                ["id" => 351, "meta" => 0, "min" => 1, "max" => 2]]],
            "52:10" => ["name" => "§cZombie Spawner", "interval" => 15, "drops" => [
                ["id" => 367, "meta" => 0, "min" => 1, "max" => 2],
                ["id" => 265, "meta" => 0, "min" => 1, "max" => 1, "chance" => 3]]],
            "52:11" => ["name" => "§cCreeper Spawner", "interval" => 18, "drops" => [
                ["id" => 289, "meta" => 0, "min" => 1, "max" => 2]]],
            "52:12" => ["name" => "§cSkeleton Spawner", "interval" => 18, "drops" => [
                ["id" => 352, "meta" => 0, "min" => 1, "max" => 2],
                ["id" => 262, "meta" => 0, "min" => 1, "max" => 2]]],
            "52:13" => ["name" => "§cSpider Spawner", "interval" => 18, "drops" => [
                ["id" => 287, "meta" => 0, "min" => 1, "max" => 2],
                ["id" => 375, "meta" => 0, "min" => 1, "max" => 1, "chance" => 30]]],
            "52:34" => ["name" => "§4Blaze Spawner", "interval" => 25, "drops" => [
                ["id" => 369, "meta" => 0, "min" => 1, "max" => 1, "chance" => 70]]],
            "52:57" => ["name" => "§4Witch Spawner", "interval" => 25, "drops" => [
                ["id" => 348, "meta" => 0, "min" => 1, "max" => 2, "chance" => 60],
                ["id" => 331, "meta" => 0, "min" => 1, "max" => 2, "chance" => 60],
                ["id" => 353, "meta" => 0, "min" => 1, "max" => 1, "chance" => 40],
                ["id" => 289, "meta" => 0, "min" => 1, "max" => 1, "chance" => 40]]],
            "52:15" => ["name" => "§5Enderman Spawner", "interval" => 40, "drops" => [
                ["id" => 368, "meta" => 0, "min" => 1, "max" => 1, "chance" => 60]]],
        ];
    }

    /** Type info with safe fallbacks (old spawners.yml files only had "money"). */
    public function getTypeInfo($typeKey) {
        $defaults = self::defaultTypes();
        $info = $this->spawners->exists($typeKey) ? $this->spawners->get($typeKey) : null;
        if (!is_array($info)) {
            $info = isset($defaults[$typeKey]) ? $defaults[$typeKey] : ["name" => "§7Spawner", "interval" => 20, "drops" => []];
        }
        if (!isset($info["name"])) {
            $info["name"] = isset($defaults[$typeKey]) ? $defaults[$typeKey]["name"] : "§7Spawner";
        }
        if (empty($info["drops"]) || !is_array($info["drops"])) {
            $info["drops"] = isset($defaults[$typeKey]) ? $defaults[$typeKey]["drops"] : [];
        }
        if (!isset($info["interval"]) || (float)$info["interval"] <= 0) {
            $info["interval"] = isset($defaults[$typeKey]) ? $defaults[$typeKey]["interval"] : 15;
        }
        return $info;
    }

    public function describeDrops(array $info) {
        $names = [];
        foreach ($info["drops"] as $d) {
            $names[] = Item::get((int)$d["id"], (int)($d["meta"] ?? 0), 1)->getName();
        }
        return implode(", ", $names);
    }

    // ---------------------------------------------------------------
    // Drop storage (per spawner): $data["storage"] = ["i319_0" => 12, ...]
    // ---------------------------------------------------------------

    public static function storageKey($id, $meta) {
        return "i" . (int)$id . "_" . (int)$meta;
    }

    public function getStorageCap(array $data) {
        $per = max(1, (int)$this->getConfig()->get("storage-cap-per-spawner", 256));
        return $per * max(1, (int)($data["count"] ?? 1));
    }

    public function getStorageTotal(array $data) {
        return (isset($data["storage"]) && is_array($data["storage"])) ? (int)array_sum($data["storage"]) : 0;
    }

    /** Short "12x Raw Porkchop" lines (max $limit) for GUI / text. */
    public function describeStorage(array $data, $limit = 5) {
        $lines = [];
        if (!isset($data["storage"]) || !is_array($data["storage"])) return $lines;
        foreach ($data["storage"] as $key => $amount) {
            if ((int)$amount <= 0) continue;
            $id = 0; $meta = 0;
            sscanf($key, "i%d_%d", $id, $meta);
            $lines[] = "§f" . (int)$amount . "x " . Item::get((int)$id, (int)$meta, 1)->getName();
            if (count($lines) >= $limit) break;
        }
        return $lines;
    }

    /**
     * Moves stored drops into the player's inventory.
     * If $dropLevel/$dropPos are given, whatever does not fit is dropped on the ground
     * (used when the spawner is removed); otherwise it stays in storage.
     * @return int[] [given, dropped]
     */
    public function collectStorage(Player $player, array &$data, $dropLevel = null, $dropPos = null) {
        $given = 0; $dropped = 0;
        $storage = (isset($data["storage"]) && is_array($data["storage"])) ? $data["storage"] : [];
        $inv = $player->getInventory();

        foreach ($storage as $key => $amount) {
            $amount = (int)$amount;
            $id = 0; $meta = 0;
            sscanf($key, "i%d_%d", $id, $meta);
            if ($amount <= 0 || $id <= 0) { unset($storage[$key]); continue; }

            while ($amount > 0) {
                $stack = min($amount, 64);
                $left  = $inv->addItem(Item::get((int)$id, (int)$meta, $stack));
                $leftCount = 0;
                foreach ($left as $l) $leftCount += $l->getCount();
                $added = $stack - $leftCount;
                $given  += $added;
                $amount -= $added;

                if ($leftCount > 0) {
                    if ($dropLevel !== null && $dropPos !== null) {
                        foreach ($left as $l) $dropLevel->dropItem($dropPos, $l);
                        $dropped += $leftCount;
                        $amount  -= $leftCount;
                    } else {
                        break; // inventory full — keep the rest stored
                    }
                }
            }

            if ($amount > 0) $storage[$key] = $amount; else unset($storage[$key]);
        }

        $data["storage"] = $storage;
        return [$given, $dropped];
    }

    /** Old versions banked coins in $data["money"]; pay that out once, then it is gone. */
    public function payLegacyMoney(Player $player, array &$data) {
        $money = isset($data["money"]) ? (float)$data["money"] : 0;
        if ($money > 0 && $this->economyType !== null) {
            $this->addMoney($player->getName(), $money);
            $player->sendTip("§aPaid out old banked coins: §e" . number_format($money, 0));
            $data["money"] = 0;
            return $money;
        }
        return 0;
    }

    /** Collect button / sneak-click / command: give stored drops, save, tell the player. */
    public function doCollect(Player $player, $key, array $data) {
        $paid = $this->payLegacyMoney($player, $data);
        list($gave, $dropped) = $this->collectStorage($player, $data);
        $this->setSpawnerByKey($key, $data);

        $left = $this->getStorageTotal($data);
        if ($gave > 0) {
            $player->sendTip("§aCollected §e{$gave}§a drop(s)." . ($left > 0 ? " §c{$left} left — inventory full!" : ""));
        } elseif ($left > 0) {
            $player->sendTip("§cInventory full! §7{$left} drop(s) still stored.");
        } elseif ($paid <= 0) {
            $player->sendTip("§cNothing to collect yet!");
        }
    }

    // ---------------------------------------------------------------
    // Spawner item factory
    // ---------------------------------------------------------------

    public function makeSpawnerItem($id, $meta, $count = 1) {
        $typeKey = $id . ":" . $meta;
        $info    = $this->spawners->exists($typeKey) ? $this->spawners->get($typeKey) : null;
        $rawName = ($info !== null) ? $info["name"] : ("§7Spawner (:" . $meta . ")");
        $item    = \pocketmine\item\Item::get((int)$id, (int)$meta, (int)$count);
        $item->setCustomName($rawName);
        return $item;
    }

    // ---------------------------------------------------------------
    // Rank limit (PurePerms) — total stacked items limit
    // ---------------------------------------------------------------

    public function getLimit($player) {
        $rankLimits = $this->getConfig()->get("rank-limits", ["default" => 5]);
        $default    = isset($rankLimits["default"]) ? (int)$rankLimits["default"] : 5;

        $groupName = null;
        $pp = $this->getServer()->getPluginManager()->getPlugin("PurePerms");
        if ($pp !== null) {
            try {
                $group = $pp->getUserDataMgr()->getGroup($player);
                if ($group !== null) $groupName = strtolower($group->getName());
            } catch (\Exception $e) {
                $this->getLogger()->warning("[MobSpawners] PurePerms lookup failed: " . $e->getMessage());
            }
        }

        if ($groupName !== null) {
            foreach ($rankLimits as $rankName => $limit) {
                if (strtolower($rankName) === $groupName) {
                    return ($limit == -1) ? 999999 : (int)$limit;
                }
            }
        }

        return $default;
    }

    // ---------------------------------------------------------------
    // Stale data cleanup (runs 3 s after enable)
    // ---------------------------------------------------------------

    public function cleanupStaleData() {
        $removed = 0;

        foreach ($this->spawnerCache as $posKey => $data) {
            if (!isset($data["x"], $data["y"], $data["z"], $data["type"], $data["typeMeta"])) {
                // Kill any text entity at this position before removing
                $worldName = $data["world"] ?? (explode(":", $posKey)[3] ?? null);
                if ($worldName !== null && isset($data["x"], $data["y"], $data["z"])) {
                    $entity = $this->getTextEntityAt($worldName, (int)$data["x"], (int)$data["y"], (int)$data["z"]);
                    if ($entity !== null && !$entity->closed) $entity->close();
                    $this->unregisterTextEntity($worldName, (int)$data["x"], (int)$data["y"], (int)$data["z"]);
                }
                $this->removeSpawnerByKey($posKey); $removed++; continue;
            }
            $parts = explode(":", $posKey);
            if (count($parts) < 4) { $this->removeSpawnerByKey($posKey); $removed++; continue; }

            $worldName = $data["world"] ?? $parts[3];
            $level = $this->getServer()->getLevelByName($worldName);
            if ($level === null) continue;

            $mx = (int)$data["x"]; $my = (int)$data["y"]; $mz = (int)$data["z"];
            $chunkX = $mx >> 4; $chunkZ = $mz >> 4;
            if (!$level->isChunkLoaded($chunkX, $chunkZ)) $level->loadChunk($chunkX, $chunkZ, false);
            if (!$level->isChunkLoaded($chunkX, $chunkZ)) continue;

            $block = $level->getBlock(new \pocketmine\math\Vector3($mx, $my, $mz));
            if ($block === null || $block->getId() === 0
                || $block->getId()     !== (int)$data["type"]
                || $block->getDamage() !== (int)$data["typeMeta"]) {
                // Block is gone — kill the floating text before removing the record
                $entity = $this->getTextEntityAt($worldName, $mx, $my, $mz);
                if ($entity !== null && !$entity->closed) $entity->close();
                $this->unregisterTextEntity($worldName, $mx, $my, $mz);
                $this->removeSpawnerByKey($posKey); $removed++;
            }
        }

        if ($removed > 0) {
            $this->getLogger()->info("[MobSpawners] Cleaned up {$removed} stale entr" . ($removed === 1 ? "y" : "ies") . ".");
        }

        // Flush removals queued during cleanup
        $this->flushAllDirty();

        // Also purge any orphaned SpawnerText entities that have no spawner record
        $this->cleanupOrphanTextEntities();
    }

    /**
     * Scans every entity in every loaded level and closes any SpawnerText
     * that has no matching spawner in the cache. This catches leftovers from
     * server restarts, /reload, or any path that didn't properly despawn text.
     */
    public function cleanupOrphanTextEntities() {
        $killed = 0;

        // Build a fast lookup set of all valid text-entity index keys
        $validKeys = [];
        foreach ($this->spawnerCache as $posKey => $data) {
            if (!isset($data["x"], $data["y"], $data["z"])) continue;
            $worldName = $data["world"] ?? (explode(":", $posKey)[3] ?? null);
            if ($worldName === null) continue;
            $validKeys[$this->textIndexKey($worldName, (int)$data["x"], (int)$data["y"], (int)$data["z"])] = true;
        }

        foreach ($this->getServer()->getLevels() as $level) {
            foreach ($level->getEntities() as $entity) {
                if (!($entity instanceof SpawnerText)) continue;
                if ($entity->closed) continue;

                $ex = (int)round($entity->x);
                $ey = (int)round($entity->y);
                $ez = (int)round($entity->z);
                $key = $this->textIndexKey($level->getName(), $ex, $ey, $ez);

                if (!isset($validKeys[$key])) {
                    $entity->close();
                    unset($this->textEntities[$key]);
                    $killed++;
                }
            }
        }

        if ($killed > 0) {
            $this->getLogger()->info("[MobSpawners] Removed {$killed} orphaned text entit" . ($killed === 1 ? "y" : "ies") . ".");
        }
    }

    // ---------------------------------------------------------------
    // Migration: legacy players.yml → per-player YMLs
    // ---------------------------------------------------------------

    private function migrateLegacyData() {
        $legacyPath = $this->getDataFolder() . "players.yml";
        if (!file_exists($legacyPath)) return;

        $this->getLogger()->info("Migrating legacy players.yml to per-player files...");
        $legacy   = new Config($legacyPath, Config::YAML);
        $migrated = 0;

        foreach ($legacy->getAll() as $posKey => $data) {
            if (!isset($data["owner"])) continue;
            if (!isset($data["enable"])) $data["enable"] = false;
            if (!isset($data["text"]))   $data["text"]   = false; // default OFF — owner must enable manually
            if (!isset($data["money"]))  $data["money"]  = 0;
            if (!isset($data["tier"]))   $data["tier"]   = 1;

            $cfg = $this->getPlayerConfig(strtolower($data["owner"]));
            $cfg->set($posKey, $data);
            $cfg->save();
            $migrated++;
        }

        rename($legacyPath, $legacyPath . ".migrated");
        $this->getLogger()->info("Migrated {$migrated} spawners. Legacy file renamed.");
    }
}
