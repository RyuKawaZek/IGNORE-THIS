<?php

namespace spawners\events;

use spawners\Main;
use spawners\entity\SpawnerInventory;
use spawners\entity\SpawnerText;
use spawners\entity\SpawnerDrop;
use pocketmine\event\Listener;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\player\PlayerItemHeldEvent;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\block\Block;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\nbt\tag\DoubleTag;
use pocketmine\nbt\tag\FloatTag;
use pocketmine\nbt\tag\ShortTag;
use pocketmine\nbt\tag\ByteTag;
use pocketmine\nbt\tag\StringTag;
use pocketmine\nbt\tag\IntTag;
use pocketmine\Player;
use pocketmine\utils\Config;

class Events implements Listener {

    private $main;
    private $worldGuardian;

    // Cached config values — read once on construct, not on every event
    private $restrictedWorlds;
    private $minDistance;
    private $nearbyRadius;
    private $maxInRadius;
    private $enableWG;
    private $allowInRegions;
    private $allowWilderness;
    private $logPlacement;

    // Placement log buffer — flushed every N placements instead of per-place
    private $placementBuffer = [];
    private $placementFlush = 5;

    public function __construct(Main $main) {
        $this->main          = $main;
        $this->worldGuardian = $main->getServer()->getPluginManager()->getPlugin("WorldGuardian");

        // Cache config values once
        $cfg = $main->getConfig();
        $this->restrictedWorlds = $cfg->get("restricted-worlds", ["spawn", "hub", "pvp"]);
        $this->minDistance      = (int)$cfg->get("min-distance-between", 5);
        $this->nearbyRadius     = (int)$cfg->get("nearby-radius", 20);
        $this->maxInRadius      = (int)$cfg->get("max-in-radius", 10);
        $this->enableWG         = (bool)$cfg->get("enable-worldguardian", true);
        $this->allowInRegions   = (bool)$cfg->get("allow-in-owned-regions", true);
        $this->allowWilderness  = (bool)$cfg->get("allow-in-wilderness", true);
        $this->logPlacement     = (bool)$cfg->get("placement", true);
    }

    // ---------------------------------------------------------------
    // Protect text entities from damage
    // ---------------------------------------------------------------

    public function onDamage(EntityDamageEvent $event) {
        if ($event->getEntity() instanceof SpawnerText) {
            $event->setCancelled();
        }
    }

    // ---------------------------------------------------------------
    // Join: restore floating text ONLY for spawners where text=true
    // Text is OFF by default and must be enabled by the owner via GUI
    // ---------------------------------------------------------------

    public function onJoin(PlayerJoinEvent $event) {
        // Floating text is NEVER auto-restored on join.
        // The owner must open the GUI and click "Enable Text" themselves.
        // This prevents spawning potentially hundreds of text entities on
        // every login, which was a major source of TPS loss.
    }

    // ---------------------------------------------------------------
    // Quit: despawn text, turn off spawner, unload config
    // ---------------------------------------------------------------

    public function onQuit(PlayerQuitEvent $event) {
        $player = $event->getPlayer();
        $name   = strtolower($player->getName());

        unset($this->main->invs[$name], $this->main->inv[$name],
              $this->main->add[$name], $this->main->remove[$name],
              $this->main->clickCooldown[$name]);

        foreach ($this->main->getAllSpawnersForPlayer($name) as $position => $data) {
            $worldName = $data["world"] ?? null;
            if ($worldName === null) {
                $parts = explode(":", $position);
                $worldName = count($parts) >= 4 ? $parts[3] : null;
            }
            if ($worldName === null) continue;

            $mx = (int)$data["x"]; $my = (int)$data["y"]; $mz = (int)$data["z"];

            // Close text entity via index — O(1)
            $entity = $this->main->getTextEntityAt($worldName, $mx, $my, $mz);
            if ($entity !== null && !$entity->closed) {
                $entity->close();
                $this->main->unregisterTextEntity($worldName, $mx, $my, $mz);
            }

            // Reset text + enable flags on quit so YAML matches reality.
            // Without this, GUI opens showing "Disable Text" even though
            // no entity exists, requiring 2 clicks to re-enable.
            $changed = false;
            if (!empty($data["enable"])) { $data["enable"] = false; $changed = true; }
            if (!empty($data["text"]))   { $data["text"]   = false; $changed = true; }
            if ($changed) {
                $this->main->setSpawnerByKey($position, $data);
            }
        }

        // Flush any pending writes for this player immediately
        $this->main->flushAllDirty();
        $this->main->unloadPlayerConfig($name);
    }

    // ---------------------------------------------------------------
    // Place: register spawner block, enforce limits/regions
    // ---------------------------------------------------------------

    public function onPlace(BlockPlaceEvent $event) {
        $player = $event->getPlayer();
        $block  = $event->getBlock();
        $level  = $player->getLevel();
        $name   = strtolower($player->getName());
        $x = (int)$block->x; $y = (int)$block->y; $z = (int)$block->z;

        if ($level === null) return;

        $typeKey = $block->getId() . ":" . $block->getDamage();
        if (!$this->main->spawners->exists($typeKey)) return;

        // Restricted worlds
        if (in_array($level->getName(), $this->restrictedWorlds, true)) {
            $player->sendTip("§cYou cannot place spawners in this world!");
            $event->setCancelled(); return;
        }

        // WorldGuardian checks
        if ($this->worldGuardian !== null && $this->enableWG) {
            $region = $this->checkRegion($player, $block);
            if ($region["hasRegion"] && !$region["canBuild"] && !$this->allowInRegions) {
                $player->sendTip("§cYou cannot place spawners in protected regions!");
                $event->setCancelled(); return;
            }
            if (!$region["hasRegion"] && !$this->allowWilderness) {
                $player->sendTip("§cYou can only place spawners in claimed regions!");
                $event->setCancelled(); return;
            }
        }

        // Proximity / stacking check — filtered by world
        $levelName = $level->getName();
        foreach ($this->main->getAllSpawners() as $position => $data) {
            $spawnWorld = $data["world"] ?? null;
            if ($spawnWorld === null) {
                $parts = explode(":", $position);
                $spawnWorld = count($parts) >= 4 ? $parts[3] : null;
            }
            if ($spawnWorld !== $levelName) continue;
            if (abs($x - $data["x"]) + abs($y - $data["y"]) + abs($z - $data["z"]) > $this->minDistance) continue;

            // Ghost-block check
            $storedBlock = $level->getBlock(new Vector3((int)$data["x"], (int)$data["y"], (int)$data["z"]));
            if ($storedBlock === null || $storedBlock->getId() === 0) continue;

            if ($block->getId() == $data["type"] && $block->getDamage() != $data["typeMeta"]) {
                $player->sendTip("§cA different spawner type is already nearby.");
                $event->setCancelled(); return;
            }

            if ($data["owner"] != $name) {
                $player->sendTip("§cThis spawner does not belong to you.");
                $event->setCancelled(); return;
            }

            if ($block->getId() == $data["type"]) {
                // Stacking onto an existing spot — does not cost a new spot
                $maxTotal = $this->main->getLimit($player);
                if ($this->countPlayerSpawnersTotal($name) >= $maxTotal) {
                    $player->sendTip("§cSpawner limit reached §8(§e{$maxTotal}§8)§c Cannot stack more.");
                    $event->setCancelled(); return;
                }
                $data["count"]++;
                $this->main->setSpawnerByKey($position, $data);

                $hand = $player->getInventory()->getItemInHand();
                $hand->getCount() > 1 ? $hand->setCount($hand->getCount() - 1) : $hand = Item::get(0);
                $player->getInventory()->setItemInHand($hand);

                $player->sendTip("§aStacked! §fTotal: §e" . $data["count"] . " §f| Used: §e" . $this->countPlayerSpawnersTotal($name) . "§f/§e{$maxTotal}");
                $event->setCancelled(); return;
            }
        }

        // Permission check
        if (!$player->hasPermission("spawners.place")) {
            $player->sendTip("§cYou don't have permission to place spawners!");
            $event->setCancelled(); return;
        }

        // Area cap
        if ($this->countNearby($x, $y, $z, $levelName, $this->nearbyRadius) >= $this->maxInRadius) {
            $player->sendTip("§cToo many spawners in this area! §8(§eMax {$this->maxInRadius}§8)");
            $event->setCancelled(); return;
        }

        // SPOT LIMIT: check distinct placement spots (not stacked count)
        $maxSpots    = $this->main->getSpotLimit($player);
        $usedSpots   = $this->main->countPlayerSpots($name);
        if ($usedSpots >= $maxSpots) {
            $player->sendTip("§cSpot limit reached §8(§e{$maxSpots} spots§8)! Break a spawner to free a spot.");
            $event->setCancelled(); return;
        }

        // Total stacked-item limit
        $maxSpawners = $this->main->getLimit($player);
        if ($this->countPlayerSpawnersTotal($name) >= $maxSpawners) {
            $player->sendTip("§cSpawner limit reached §8(§e{$maxSpawners}§8)!");
            $event->setCancelled(); return;
        }

        // Register spawner — text defaults to FALSE; owner enables via GUI
        $key = "$x:$y:$z:" . $levelName;
        $this->main->setSpawnerByKey($key, [
            "owner"     => $name,
            "id"        => mt_rand(9999, 99999),
            "type"      => $block->getId(),
            "typeMeta"  => $block->getDamage(),
            "x"         => $x, "y" => $y, "z" => $z,
            "world"     => $levelName,
            "text"      => false,   // TEXT CHANGE: off by default, owner enables manually
            "enable"    => false,
            "count"     => 1,
            "tier"      => 1,
            "timer"     => 0,
            "fuelTimer" => 120,
            "fuels"     => 0,
            "money"     => 0,       // legacy (old versions banked coins here)
            "storage"   => [],      // drops produced by the spawner
            "progress"  => 0,
            "players"   => [$name],
        ]);

        
        $info  = $this->main->spawners->get($typeKey);
        $sname = ($info !== null) ? $info["name"] : "Unknown Spawner";

        // TEXT CHANGE: no floating text spawned on placement — owner must enable via GUI
        $spotsLeft = $maxSpots - ($usedSpots + 1);
        $player->sendTip("§aSpawner placed! §fAdd §bemeralds §ffor fuel then §aTurn ON§f in GUI\n          §7Spots used: §e" . ($usedSpots + 1) . "§f/§e{$maxSpots} §7| Enable floating text in GUI.");
        
        // Buffered placement log
        if ($this->logPlacement) {
            $this->placementBuffer[] = [
                "player"    => $player->getName(),
                "spawner"   => $typeKey,
                "position"  => [$x, $y, $z],
                "world"     => $levelName,
                "timestamp" => time(),
            ];
            if (count($this->placementBuffer) >= $this->placementFlush) {
                $this->flushPlacementLog();
            }
        }
    }

    /** Write buffered placement entries to disk. */
    private function flushPlacementLog() {
        if (empty($this->placementBuffer)) return;
        $log  = new Config($this->main->getDataFolder() . "placement_log.yml", Config::YAML);
        $logs = $log->getAll();
        foreach ($this->placementBuffer as $entry) $logs[] = $entry;
        $log->setAll($logs);
        $log->save();
        $this->placementBuffer = [];
    }

    // ---------------------------------------------------------------
    // Break: drop spawner + refund gems + pay banked money
    // ---------------------------------------------------------------

    public function onBreak(BlockBreakEvent $event) {
        $player = $event->getPlayer();
        $block  = $event->getBlock();
        $level  = $player->getLevel();
        $name   = strtolower($player->getName());
        $key    = $block->x . ":" . $block->y . ":" . $block->z . ":" . $level->getName();

        if ($level === null) return;
        if (!$this->main->spawnerExists($key)) return;

        $spawner = $this->main->getSpawnerByKey($key);
        if ($spawner === null) return;

        if ($block->getId() !== (int)$spawner["type"] || $block->getDamage() !== (int)$spawner["typeMeta"]) {
            $this->main->removeSpawnerByKey($key); return;
        }

        if ($spawner["owner"] != $name && !$player->hasPermission("spawners.op")) {
            $player->sendTip("§cThis spawner does not belong to you.");
            $event->setCancelled(); return;
        }

        $pos = new Vector3($block->x, $block->y, $block->z);
        $level->dropItem($pos, $this->main->makeSpawnerItem((int)$spawner["type"], (int)$spawner["typeMeta"], (int)$spawner["count"]));

        // 50% gem refund
        $tier      = isset($spawner["tier"]) ? (int)$spawner["tier"] : 1;
        $gemRefund = $this->calculateGemRefund($tier);
        if ($gemRefund > 0 && $this->main->economyType === "ZEconomy") {
            \Zeketsu\ZEconomy\EconomyAPI::getInstance()->addGems($player->getName(), $gemRefund);
            $player->sendTip("§aRefunded §e{$gemRefund}§f gem(s) to your ZEconomy balance.");
        }

        $fuelDrop = max(0, (int)$spawner["fuels"] - 1);
        if ($fuelDrop > 0) $level->dropItem($pos, Item::get(388, 0, $fuelDrop));

        // Hand over stored drops (what doesn't fit in the inventory is dropped here)
        $this->main->payLegacyMoney($player, $spawner);
        list($gave, $dropped) = $this->main->collectStorage($player, $spawner, $level, $pos);
        if ($gave + $dropped > 0) {
            $player->sendTip("§aCollected §e" . ($gave + $dropped) . "§f stored drop(s)." . ($dropped > 0 ? " §7({$dropped} dropped - inventory full)" : ""));
        }

        $level->setBlock($pos, Block::get(0));

        // Close text via index — O(1)
        $worldName = $level->getName();
        $mx = (int)$spawner["x"]; $my = (int)$spawner["y"]; $mz = (int)$spawner["z"];
        $entity = $this->main->getTextEntityAt($worldName, $mx, $my, $mz);
        if ($entity !== null && !$entity->closed) $entity->close();
        $this->main->unregisterTextEntity($worldName, $mx, $my, $mz);

        // TPS FIX: removeSpawnerByKey now queues to dirty instead of immediate save
        $this->main->removeSpawnerByKey($key);
        $player->sendTip("§aRemoved §e" . $spawner["count"] . "§f spawner(s). Spot freed.");
        $event->setCancelled();
    }

    // ---------------------------------------------------------------
    // Right-click with emerald = add fuel
    // ---------------------------------------------------------------

    public function onFuel(PlayerInteractEvent $event) {
        $player = $event->getPlayer();
        $block  = $event->getBlock();
        $item   = $event->getItem();
        $level  = $player->getLevel();
        $key    = $block->x . ":" . $block->y . ":" . $block->z . ":" . $level->getName();

        if ($level === null) return;
        if ($item->getId() !== 388 || !$this->main->spawnerExists($key)) return;

        $data = $this->main->getSpawnerByKey($key);
        if ($data === null) return;
        if ($block->getId() !== (int)$data["type"]) return;

        $playerList = array_flip($data["players"]);
        if (!isset($playerList[strtolower($player->getName())])) {
            $player->sendTip("§l§c»§r This spawner does not belong to you."); return;
        }

        $newTimer = (int)$data["timer"] + 90;
        if ($newTimer > 3600) {
            $player->sendTip("§l§c»§r Fuel tank full! Max is 60 minutes."); return;
        }

        $data["timer"]     = $newTimer;
        $data["fuelTimer"] = $newTimer;
        $data["fuels"]     = (int)$data["fuels"] + 1;
        $this->main->setSpawnerByKey($key, $data);

        $item->getCount() > 1 ? $item->setCount($item->getCount() - 1) : $item = Item::get(0);
        $player->getInventory()->setItemInHand($item);

        $min = (int)floor($newTimer / 60); $sec = $newTimer % 60;
        $player->sendTip("§l§a»§r Fuel added! Runtime: §f" . ($min > 0 ? "{$min}m " : "") . "{$sec}s §7| Open GUI → §aTurn ON");
        $event->setCancelled();
    }

    // ---------------------------------------------------------------
    // Right-click on spawner = open GUI
    // ---------------------------------------------------------------

    public function onInteract(PlayerInteractEvent $event) {
        $player = $event->getPlayer();
        $block  = $event->getBlock();
        $item   = $event->getItem();
        $level  = $player->getLevel();
        $name   = strtolower($player->getName());
        $key    = $block->x . ":" . $block->y . ":" . $block->z . ":" . $level->getName();

        if ($level === null) return;
        if (!$this->main->spawnerExists($key)) return;
        if ($event->getAction() !== PlayerInteractEvent::RIGHT_CLICK_BLOCK) return;

        $data = $this->main->getSpawnerByKey($key);
        if ($data === null) return;

        if ($block->getId() !== (int)$data["type"]) {
            $this->main->removeSpawnerByKey($key); return;
        }

        $playerList = array_flip($data["players"]);
        if (!isset($playerList[$name]) && !$player->hasPermission("spawners.op")) {
            $player->sendTip("§cThis spawner does not belong to you."); return;
        }

        if ($item->getId() === 388 || $item->getId() === $data["type"]) return;

        // Sneak + right-click = quick-collect without GUI
        if ($player->isSneaking()) {
            $this->main->doCollect($player, $key, $data);
            $event->setCancelled();
            return;
        }

        $typeKey = $data["type"] . ":" . $data["typeMeta"];
        $info    = $this->main->spawners->exists($typeKey) ? $this->main->spawners->get($typeKey) : null;
        $sname   = ($info !== null) ? $info["name"] : "Spawner";
        $tier    = isset($data["tier"]) ? (int)$data["tier"] : 1;

        $inventory = new SpawnerInventory($this->main, $player, $sname, $tier);
        $this->main->invs[$name] = $key;
        $this->main->inv[$name]  = $inventory;
        $player->addWindow($inventory);
    }

    // ---------------------------------------------------------------
    // GUI button handler  (with click-cooldown to prevent spam lag)
    // ---------------------------------------------------------------

    // ---------------------------------------------------------------
    // Rename guard — fires when player switches held item (including
    // after anvil rename). Resets the custom name if tampered with.
    // Far simpler and more reliable than InventoryTransactionEvent.
    // ---------------------------------------------------------------

    public function onItemHeld(PlayerItemHeldEvent $event) {
        $player = $event->getPlayer();
        $item   = $event->getItem();
        $meta   = $item->getDamage();
        $typeKey = $item->getId() . ":" . $meta;

        if (!$this->main->spawners->exists($typeKey)) return;

        $expected = $this->main->spawners->get($typeKey)["name"] ?? null;
        if ($expected === null) return;
        if ($item->getCustomName() === $expected) return;

        // Name was changed — silently restore it in hand
        $item->setCustomName($expected);
        $player->getInventory()->setItemInHand($item);
    }

    public function onTransaction(InventoryTransactionEvent $event) {
        $transactions = $event->getTransaction();
        $player       = $transactions->getPlayer();
        $name         = strtolower($player->getName());
        $level        = $player->getLevel();

        if ($level === null) return;
        if (!isset($this->main->invs[$name])) return;

        // 200 ms cooldown between GUI clicks
        $now = microtime(true);
        if (isset($this->main->clickCooldown[$name]) && ($now - $this->main->clickCooldown[$name]) < 0.2) {
            $event->setCancelled(); return;
        }
        $this->main->clickCooldown[$name] = $now;

        $key     = $this->main->invs[$name];
        $inv     = $this->main->inv[$name] ?? null;
        $spawner = $this->main->getSpawnerByKey($key);

        if ($spawner === null || $inv === null) return;

        foreach ($transactions->getTransactions() as $tx) {
            $itemName = $tx->getTargetItem()->getCustomName();

            if ($itemName === "§aTurn ON") {
                if ((int)$spawner["timer"] <= 0) {
                    $player->sendTip("§cNo fuel! Add emeralds first §8(§fright-click§8).");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                $spawner["enable"] = true;
                $this->main->setSpawnerByKey($key, $spawner);
                $player->sendTip("§aSpawner turned §aON§f!");
                $inv->onClose($player); $event->setCancelled();

            } elseif ($itemName === "§cTurn OFF") {
                $spawner["enable"] = false;
                $this->main->setSpawnerByKey($key, $spawner);
                $player->sendTip("§cSpawner turned §cOFF§f.");
                $inv->onClose($player); $event->setCancelled();

            } elseif (strpos($itemName, "§aUpgrade") === 0) {
                $tier = isset($spawner["tier"]) ? (int)$spawner["tier"] : 1;
                $cost = $this->main->getUpgradeCost($tier);

                if ($cost === -1) {
                    $player->sendTip("§cAlready at max tier!");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                if ($this->main->economyType !== "ZEconomy") {
                    $player->sendTip("§cUpgrades require ZEconomy.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }

                $gems = $this->main->getGems($name);
                if ($gems < $cost) {
                    $player->sendTip("§cNeed §e{$cost}§c gems to upgrade. §7You have §e{$gems}§c.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                if (!$this->main->deductGems($name, $cost)) {
                    $player->sendTip("§cFailed to deduct gems. Try again.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }

                $spawner["tier"] = $tier + 1;
                $this->main->setSpawnerByKey($key, $spawner);

                $newTier  = $tier + 1;
                $tierName = Main::$tierNames[$newTier] ?? ("Tier " . $newTier);
                $multi    = Main::$tierMultipliers[$newTier] ?? 1;
                $player->sendTip("§aUpgraded to §e" . $tierName . "§f! Rate: §a×{$multi}");
                $inv->onClose($player); $event->setCancelled();

            } elseif ($itemName === "§aEnable Text") {
                // TEXT CHANGE: only the owner can enable floating text
                if ($spawner["owner"] !== $name && !$player->hasPermission("spawners.op")) {
                    $player->sendTip("§cOnly the owner can enable floating text.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                $spawner["text"] = true;
                $this->main->setSpawnerByKey($key, $spawner);
                $mx = (int)$spawner["x"]; $my = (int)$spawner["y"]; $mz = (int)$spawner["z"];
                $worldName = $level->getName();
                $existing  = $this->main->getTextEntityAt($worldName, $mx, $my, $mz);
                if ($level->isChunkLoaded($mx >> 4, $mz >> 4) && ($existing === null || $existing->closed)) {
                    $typeKey = $spawner["type"] . ":" . $spawner["typeMeta"];
                    $info    = $this->main->spawners->exists($typeKey) ? $this->main->spawners->get($typeKey) : null;
                    $sname   = ($info !== null) ? $info["name"] : "Unknown Spawner";
                    $tier    = isset($spawner["tier"]) ? (int)$spawner["tier"] : 1;
                    $this->spawnText($player, $sname, $tier, $mx, $my, $mz, !empty($spawner["enable"]));
                }
                $player->sendTip("§aSpawner text enabled.");
                $inv->onClose($player); $event->setCancelled();

            } elseif ($itemName === "§cDisable Text") {
                // TEXT CHANGE: only the owner can disable floating text
                if ($spawner["owner"] !== $name && !$player->hasPermission("spawners.op")) {
                    $player->sendTip("§cOnly the owner can disable floating text.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                $spawner["text"] = false;
                $this->main->setSpawnerByKey($key, $spawner);
                $mx = (int)$spawner["x"]; $my = (int)$spawner["y"]; $mz = (int)$spawner["z"];
                $worldName = $level->getName();
                $entity = $this->main->getTextEntityAt($worldName, $mx, $my, $mz);
                if ($entity !== null && !$entity->closed) $entity->close();
                $this->main->unregisterTextEntity($worldName, $mx, $my, $mz);
                $player->sendTip("§cSpawner text disabled.");
                $inv->onClose($player); $event->setCancelled();

            } elseif ($itemName === "§aCollect Drops") {
                $this->main->doCollect($player, $key, $spawner);
                $inv->onClose($player); $event->setCancelled();

            } elseif ($itemName === "§aAdd Player") {
                if ($spawner["owner"] != $name || isset($this->main->add[$name]) || isset($this->main->remove[$name])) {
                    $player->sendTip("§cYou can't do that right now.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                $player->sendTip("§aType the player's name to add, or 'cancel'.");
                $this->main->add[$name] = $key;
                $inv->onClose($player); $event->setCancelled();

            } elseif ($itemName === "§cRemove Player") {
                if ($spawner["owner"] != $name || isset($this->main->add[$name]) || isset($this->main->remove[$name])) {
                    $player->sendTip("§cYou can't do that right now.");
                    $inv->onClose($player); $event->setCancelled(); return;
                }
                $player->sendTip("§aType the player's name to remove, or 'cancel'.");
                $this->main->remove[$name] = $key;
                $inv->onClose($player); $event->setCancelled();

            } else {
                $event->setCancelled();
            }
        }
    }

    // ---------------------------------------------------------------
    // Inventory rename guard
    // ---------------------------------------------------------------

    // ---------------------------------------------------------------
    // Chat: add/remove player via name input
    // ---------------------------------------------------------------

    public function onChat(PlayerChatEvent $event) {
        $player  = $event->getPlayer();
        $message = $event->getMessage();
        $name    = strtolower($player->getName());

        if (isset($this->main->add[$name])) {
            $event->setCancelled();
            if ($message === "cancel") {
                $player->sendTip("§aCancelled."); unset($this->main->add[$name]); return;
            }
            $target = $this->main->getServer()->getPlayer($message);
            if (!$target) { $player->sendTip("§cPlayer not found."); return; }
            if (strtolower($target->getName()) === $name) { $player->sendTip("§cCan't add yourself."); return; }
            $spawner = $this->main->getSpawnerByKey($this->main->add[$name]);
            if ($spawner === null) { unset($this->main->add[$name]); return; }
            foreach ($spawner["players"] as $p) {
                if ($p === strtolower($target->getName())) { $player->sendTip("§cAlready added."); return; }
            }
            $spawner["players"][] = strtolower($target->getName());
            $this->main->setSpawnerByKey($this->main->add[$name], $spawner);
            $player->sendTip("§aAdded §e" . $target->getName() . "§f.");
            unset($this->main->add[$name]);

        } elseif (isset($this->main->remove[$name])) {
            $event->setCancelled();
            if ($message === "cancel") {
                $player->sendTip("§aCancelled."); unset($this->main->remove[$name]); return;
            }
            $target = $this->main->getServer()->getPlayer($message);
            if (!$target) { $player->sendTip("§cPlayer not found."); return; }
            $spawner    = $this->main->getSpawnerByKey($this->main->remove[$name]);
            if ($spawner === null) { unset($this->main->remove[$name]); return; }
            $targetName = strtolower($target->getName());
            if (!in_array($targetName, $spawner["players"])) { $player->sendTip("§cPlayer not in list."); return; }
            $spawner["players"] = array_values(array_filter($spawner["players"], function($p) use ($targetName) { return $p !== $targetName; }));
            $this->main->setSpawnerByKey($this->main->remove[$name], $spawner);
            $player->sendTip("§aRemoved §e" . $target->getName() . "§f.");
            unset($this->main->remove[$name]);
        }
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function spawnText($player, $spawnerName, $tier, $x, $y, $z, $enabled) {
        $level = $player->getLevel();
        if ($level === null || !$level->isChunkLoaded($x >> 4, $z >> 4)) return;
        $chunk = $level->getChunk($x >> 4, $z >> 4);
        if ($chunk === null) return;
        $this->_spawnTextEntity($level, $chunk, $player->getName(), $spawnerName, $tier, $x, $y, $z, $enabled);
    }

    private function spawnTextForLevel($level, $ownerName, $spawnerName, $tier, $x, $y, $z, $enabled) {
        if ($level === null || !$level->isChunkLoaded($x >> 4, $z >> 4)) return;
        $chunk = $level->getChunk($x >> 4, $z >> 4);
        if ($chunk === null) return;
        $this->_spawnTextEntity($level, $chunk, $ownerName, $spawnerName, $tier, $x, $y, $z, $enabled);
    }

    private function _spawnTextEntity($level, $chunk, $ownerName, $spawnerName, $tier, $x, $y, $z, $enabled) {
        $tierLabel = Main::$tierNames[$tier] ?? ("Tier " . $tier);
        $status    = $enabled ? "§aON" : "§cOFF";
        $label     = $spawnerName . " " . $tierLabel . "\n§7Owner: §f" . $ownerName . "\n§7Status: " . $status;

        $nbt = new CompoundTag("", [
            "Pos"               => new ListTag("Pos", [new DoubleTag("", $x + 0.5), new DoubleTag("", $y + 0.3), new DoubleTag("", $z + 0.5)]),
            "Rotation"          => new ListTag("Rotation", [new FloatTag("", 0), new FloatTag("", 0)]),
            "Motion"            => new ListTag("Motion", [new DoubleTag("", 0), new DoubleTag("", 0), new DoubleTag("", 0)]),
            "Health"            => new ShortTag("Health", 20),
            "MaxHealth"         => new ShortTag("MaxHealth", 20),
            "CustomName"        => new StringTag("CustomName", $spawnerName),
            "CustomNameVisible" => new ByteTag("CustomNameVisible", 1),
        ]);
        $entity = new SpawnerText($chunk, $nbt);
        $entity->setNameTag($label);
        $entity->setNameTagVisible(true);
        $entity->spawnToAll();

        $this->main->registerTextEntity($entity, $level->getName(), $x, $y, $z);
    }

    private function spawnDrop($player, $itemId, $x, $y, $z) {
        $level = $player->getLevel();
        if ($level === null || !$level->isChunkLoaded($x >> 4, $z >> 4)) return;
        $chunk = $level->getChunk($x >> 4, $z >> 4);
        if ($chunk === null) return;

        $nbt = new CompoundTag("", [
            "Pos"      => new ListTag("Pos", [new DoubleTag("", $x + 0.5), new DoubleTag("", $y + 3), new DoubleTag("", $z + 0.5)]),
            "Rotation" => new ListTag("Rotation", [new FloatTag("", 0), new FloatTag("", 0)]),
            "Motion"   => new ListTag("Motion", [new DoubleTag("", 0), new DoubleTag("", 0), new DoubleTag("", 0)]),
            "Health"   => new DoubleTag("Health", 1),
            "ItemId"   => new IntTag("ItemId", $itemId),
        ]);
        $drop = Entity::createEntity("SpawnerDrop", $chunk, $nbt);
        if ($drop !== null) $drop->spawnToAll();
    }

    private function countNearby($x, $y, $z, $levelName, $radius) {
        $count   = 0;
        $radius2 = $radius * $radius;
        foreach ($this->main->getAllSpawners() as $key => $data) {
            $spawnWorld = $data["world"] ?? null;
            if ($spawnWorld === null) {
                $parts = explode(":", $key);
                $spawnWorld = count($parts) >= 4 ? $parts[3] : null;
            }
            if ($spawnWorld !== $levelName) continue;
            $dx = $x - $data["x"]; $dy = $y - $data["y"]; $dz = $z - $data["z"];
            if (($dx * $dx + $dy * $dy + $dz * $dz) <= $radius2) $count++;
        }
        return $count;
    }

    private function countPlayerSpawnersTotal($name) {
        $total = 0;
        foreach ($this->main->getAllSpawnersForPlayer($name) as $data) {
            if ($this->main->spawners->exists($data["type"] . ":" . $data["typeMeta"])) {
                $total += isset($data["count"]) ? (int)$data["count"] : 1;
            }
        }
        return $total;
    }

    private function calculateGemRefund($tier) {
        $costs = $this->main->getConfig()->get("upgrade-costs", [1 => 0, 2 => 5, 3 => 15, 4 => 30, 5 => 60]);
        $spent = 0;
        for ($t = 2; $t <= $tier; $t++) {
            $spent += isset($costs[$t]) ? (int)$costs[$t] : 0;
        }
        return (int)floor($spent * 0.5);
    }

    private function checkRegion($player, $block) {
        $result = ["hasRegion" => false, "canBuild" => false];
        if ($this->worldGuardian === null) return $result;
        try {
            if (method_exists($this->worldGuardian, "getRegionAt")) {
                $region = $this->worldGuardian->getRegionAt($block->getLevel(), $block->x, $block->y, $block->z);
                if ($region !== null) {
                    $result["hasRegion"] = true;
                    if ((method_exists($region, "getOwners") && (in_array(strtolower($player->getName()), $region->getOwners()) || in_array("*", $region->getOwners()))) ||
                        (method_exists($region, "canBuild") && $region->canBuild($player))) {
                        $result["canBuild"] = true;
                    }
                }
            } elseif (method_exists($this->worldGuardian, "isInRegion")) {
                if ($this->worldGuardian->isInRegion($block->getLevel()->getName(), $block->x, $block->y, $block->z)) {
                    $result["hasRegion"] = true;
                    $result["canBuild"]  = method_exists($this->worldGuardian, "canBuild") && $this->worldGuardian->canBuild($player, $block->getLevel()->getName(), $block->x, $block->y, $block->z);
                }
            }
        } catch (\Exception $e) {
            $this->main->getLogger()->warning("WorldGuardian check failed: " . $e->getMessage());
        }
        return $result;
    }
}
