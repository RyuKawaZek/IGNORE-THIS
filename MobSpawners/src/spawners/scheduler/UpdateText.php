<?php

namespace spawners\scheduler;

use spawners\Main;
use spawners\entity\SpawnerText;
use pocketmine\scheduler\PluginTask;
use pocketmine\math\Vector3;

/**
 * Refreshes floating name-tags every 3 seconds (60 ticks).
 *
 * TPS fixes applied:
 *  - Interval raised from 20 → 60 ticks (players cannot tell the difference).
 *  - Skips worlds with no online players entirely.
 *  - Block-existence check runs only every 5 calls (~15 s) to cut getBlock() cost.
 *  - Uses Main::$textEntities index for O(1) entity lookup — no entity loop.
 *  - Reads world/coords directly from $data fields; no explode() on every entry.
 */
class UpdateText extends PluginTask {

    private $main;
    private $checkCounter = 0;

    public function __construct(Main $main) {
        parent::__construct($main);
        $this->main = $main;
    }

    public function onRun($tick) {
        $this->checkCounter++;
        $doBlockCheck = ($this->checkCounter % 5 === 0); // full block check every ~15 s

        // Build a quick set of worlds that have at least one online player
        $activeWorlds = [];
        foreach ($this->main->getServer()->getOnlinePlayers() as $p) {
            $lvl = $p->getLevel();
            if ($lvl !== null) $activeWorlds[$lvl->getName()] = true;
        }

        // Nothing to update if nobody is online
        if (empty($activeWorlds)) return;

        foreach ($this->main->getAllSpawners() as $position => $data) {
            // Use stored fields directly — no explode() needed
            $worldName = $data["world"] ?? null;
            if ($worldName === null) {
                // Fallback for entries that pre-date the "world" field
                $parts = explode(":", $position);
                if (count($parts) < 4) continue;
                $worldName = $parts[3];
            }

            if (!isset($activeWorlds[$worldName])) continue; // skip empty worlds

            // Only show text if owner enabled it
            if (empty($data["text"])) continue;

            $level = $this->main->getServer()->getLevelByName($worldName);
            if ($level === null) continue;

            $mx = (int)$data["x"]; $my = (int)$data["y"]; $mz = (int)$data["z"];

            // Periodic stale-block check (cheaper than every 3 s)
            if ($doBlockCheck && $level->isChunkLoaded($mx >> 4, $mz >> 4)) {
                $block = $level->getBlock(new Vector3($mx, $my, $mz));
                if ($block === null || $block->getId() === 0
                    || $block->getId()     !== (int)$data["type"]
                    || $block->getDamage() !== (int)$data["typeMeta"]) {
                    // Stale — remove data and kill text entity
                    $entity = $this->main->getTextEntityAt($worldName, $mx, $my, $mz);
                    if ($entity !== null && !$entity->closed) $entity->close();
                    $this->main->unregisterTextEntity($worldName, $mx, $my, $mz);
                    $this->main->removeSpawnerByKey($position);
                    continue;
                }
            }

            // Fetch cached text entity — O(1) lookup, no entity iteration
            $entity = $this->main->getTextEntityAt($worldName, $mx, $my, $mz);
            if ($entity === null || $entity->closed) continue;

            $typeKey = $data["type"] . ":" . $data["typeMeta"];
            $info    = $this->main->spawners->exists($typeKey) ? $this->main->spawners->get($typeKey) : null;
            $sname   = ($info !== null) ? $info["name"] : "Spawner";

            $tier    = isset($data["tier"]) ? (int)$data["tier"] : 1;
            $tierLbl = Main::$tierNames[$tier] ?? ("Tier " . $tier);
            $multi   = Main::$tierMultipliers[$tier] ?? 1;
            $status  = !empty($data["enable"]) ? "§aON" : "§cOFF";

            $stored = $this->main->getStorageTotal($data);
            $cap    = $this->main->getStorageCap($data);

            $min  = (int)floor($data["timer"] / 60);
            $sec  = (int)$data["timer"] % 60;
            $fuel = ($min > 0 ? "{$min}m " : "") . "{$sec}s";

            $label =
                "§l{$sname} §r§7({$tierLbl})\n" .
                "§7Owner: §f{$data["owner"]}\n" .
                "§7Status: {$status} §8| §7Fuel: §f{$fuel}\n" .
                "§7Stored: §e{$stored}§7/{$cap}\n" .
                "§7Count: §f{$data["count"]} §8| §7Boost: §a×{$multi}";

            $entity->setNameTag($label);
        }
    }
}
