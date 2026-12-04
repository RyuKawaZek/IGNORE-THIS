<?php

namespace spawners\scheduler;

use spawners\Main;
use pocketmine\scheduler\PluginTask;

/**
 * Flushes dirty spawner data to disk every 5 seconds (100 ticks).
 * Only writes player files that actually have pending changes,
 * so servers with many offline players see zero I/O cost.
 *
 * removeSpawnerByKey() no longer calls ->save() directly — it just
 * marks dirty and lets this task handle it, eliminating surprise
 * synchronous disk writes mid-tick.
 */
class SaveTask extends PluginTask {

    private $main;

    public function __construct(Main $main) {
        parent::__construct($main);
        $this->main = $main;
    }

    public function onRun($tick) {
        $this->main->flushAllDirty();
    }
}
