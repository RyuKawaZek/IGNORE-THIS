<?php

namespace spawners\scheduler;

use spawners\Main;
use pocketmine\scheduler\PluginTask;

/**
 * Runs every second (20 ticks).
 * Active spawners produce mob DROPS (items) into their own storage; the owner collects
 * them from the GUI. No money is ever generated here.
 * All data comes from the in-memory cache — no disk reads.
 */
class Timer extends PluginTask {

    private $main;

    public function __construct(Main $main) {
        parent::__construct($main);
        $this->main = $main;
    }

    public function onRun($tick) {
        foreach ($this->main->getAllSpawners() as $position => $data) {
            // Skip disabled spawners early — avoids all further work
            if (empty($data["enable"])) continue;

            // Only runs while owner is online
            $owner = $this->main->getServer()->getPlayerExact($data["owner"]);
            if ($owner === null) {
                $data["enable"] = false;
                $this->main->setSpawnerByKey($position, $data);
                continue;
            }

            // Fuel exhausted — shut down (stored drops stay until collected)
            if ((int)$data["timer"] <= 1) {
                $data["enable"]    = false;
                $data["timer"]     = 0;
                $data["fuelTimer"] = 120;
                $data["fuels"]     = 0;
                $this->main->setSpawnerByKey($position, $data);
                $owner->sendTip("§e[Spawner] Out of fuel §7— collect your drops!");
                continue;
            }

            $count   = max(1, (int)$data["count"]);
            $storage = (isset($data["storage"]) && is_array($data["storage"])) ? $data["storage"] : [];
            $total   = (int)array_sum($storage);
            $cap     = $this->main->getStorageCap($data);

            // Storage full — pause completely (no production, no fuel burned)
            if ($total >= $cap) continue;

            // ---- Production --------------------------------------------------
            $typeKey    = $data["type"] . ":" . $data["typeMeta"];
            $info       = $this->main->getTypeInfo($typeKey);
            $tier       = isset($data["tier"]) ? (int)$data["tier"] : 1;
            $multiplier = Main::$tierMultipliers[$tier] ?? 1;
            $interval   = max(1.0, (float)$info["interval"]);

            $progress = (float)($data["progress"] ?? 0) + ($multiplier * $count) / $interval;
            $cycles   = (int)floor($progress);
            if ($cycles > 0) {
                $progress -= $cycles;
                $cycles = min($cycles, 100);
                for ($c = 0; $c < $cycles && $total < $cap; $c++) {
                    foreach ($info["drops"] as $drop) {
                        $chance = isset($drop["chance"]) ? (int)$drop["chance"] : 100;
                        if ($chance < 100 && mt_rand(1, 100) > $chance) continue;

                        $min = max(1, (int)($drop["min"] ?? 1));
                        $max = max($min, (int)($drop["max"] ?? $min));
                        $amt = min(mt_rand($min, $max), $cap - $total);
                        if ($amt <= 0) break 2;

                        $k = Main::storageKey($drop["id"], $drop["meta"] ?? 0);
                        $storage[$k] = (isset($storage[$k]) ? (int)$storage[$k] : 0) + $amt;
                        $total += $amt;
                    }
                }
            }
            $data["progress"] = $progress;
            $data["storage"]  = $storage;

            // ---- Fuel --------------------------------------------------------
            $data["timer"] = (int)$data["timer"] - 1;

            // Burn one fuel unit every 120 ticks (2 min)
            if ((int)$data["fuelTimer"] <= 1) {
                $data["fuelTimer"] = 120;
                if ((int)$data["fuels"] > 0) $data["fuels"]--;
            } else {
                $data["fuelTimer"]--;
            }

            // Out of fuels — stop
            if ((int)$data["fuels"] <= 0 && (int)$data["fuelTimer"] == 120) {
                $data["enable"] = false;
                $data["timer"]  = 0;
            }

            $this->main->setSpawnerByKey($position, $data);
        }
    }
}
