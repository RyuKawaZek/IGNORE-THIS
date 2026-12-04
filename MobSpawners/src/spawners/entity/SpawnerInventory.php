<?php

namespace spawners\entity;

use spawners\Main;
use pocketmine\inventory\CustomInventory;
use pocketmine\inventory\InventoryType;
use pocketmine\inventory\FakeBlockMenu;
use pocketmine\network\protocol\UpdateBlockPacket;
use pocketmine\nbt\tag\{CompoundTag, StringTag, IntTag};
use pocketmine\network\protocol\BlockEntityDataPacket;
use pocketmine\item\Item;
use pocketmine\Player;
use pocketmine\nbt\NBT;
use pocketmine\tile\Tile;

class SpawnerInventory extends CustomInventory {

    private $custom = "";
    private $tier   = 1;
    public $main;

    public function __construct(Main $main, Player $p, $name = "", $tier = 1) {
        $this->main   = $main;
        $this->tier   = $tier;
        $this->custom = $name;
        $type = InventoryType::get(InventoryType::CHEST);
        $menu = new FakeBlockMenu($this, $p->add(0, 2));
        parent::__construct($menu, $type);
    }

    public function onOpen(Player $who) {
        $name        = strtolower($who->getName());
        $this->menu  = $menu = new FakeBlockMenu($this, $who->add(0, 2));

        // Send fake chest block to client
        $pk          = new UpdateBlockPacket();
        $pk->x       = $menu->x; $pk->y = $menu->y; $pk->z = $menu->z;
        $pk->blockId = 54; $pk->blockData = 0;
        $pk->flags   = UpdateBlockPacket::FLAG_ALL;
        $who->dataPacket($pk);

        $c = new CompoundTag("", [
            new StringTag("id", Tile::CHEST),
            new IntTag("x", (int)$menu->x),
            new IntTag("y", (int)$menu->y),
            new IntTag("z", (int)$menu->z),
        ]);
        if ($this->custom !== "") {
            $c->CustomName = new StringTag("CustomName", $this->custom);
        }

        $nbt          = new NBT(NBT::LITTLE_ENDIAN);
        $nbt->setData($c);
        $pk2          = new BlockEntityDataPacket();
        $pk2->x       = $menu->x; $pk2->y = $menu->y; $pk2->z = $menu->z;
        $pk2->namedtag = $nbt->write(true);

        $inv     = $menu->getInventory();
        $spawner = $this->main->getSpawnerByKey($this->main->invs[$name] ?? "");

        if ($spawner === null) {
            $who->dataPacket($pk2); parent::onOpen($who); return;
        }

        $isEnabled = $spawner["enable"] ?? false;
        $tier      = isset($spawner["tier"]) ? (int)$spawner["tier"] : 1;
        $tierLbl   = Main::$tierNames[$tier] ?? "Tier " . $tier;
        $multi     = Main::$tierMultipliers[$tier] ?? 1;
        $cost      = $this->main->getUpgradeCost($tier);
        $maxTier   = $this->main->getMaxTier();

        // Player's current gem balance from ZEconomy
        $gems      = $this->main->getGems($name);

        // ── Row 0: Player management + text toggle + ON/OFF ──────────

        // Glass pane fillers
        $inv->setItem(0, Item::get(102, 0, 1));
        $inv->setItem(1, Item::get(102, 0, 1));
        $inv->setItem(2, Item::get(102, 0, 1));

        // Add / remove player
        $inv->setItem(3, Item::get(340, 0, 1)->setCustomName("§aAdd Player"));
        $inv->setItem(4, Item::get(340, 0, 1)->setCustomName("§cRemove Player"));

        $inv->setItem(5, Item::get(102, 0, 1));

        // Text toggle
        if ($spawner["text"] ?? false) {
            $inv->setItem(6, Item::get(351, 10, 1)->setCustomName("§cDisable Text"));
        } else {
            $inv->setItem(6, Item::get(351, 1, 1)->setCustomName("§aEnable Text"));
        }

        // ON / OFF toggle
        if ($isEnabled) {
            $inv->setItem(7, Item::get(152, 0, 1)->setCustomName("§cTurn OFF"));
        } else {
            $inv->setItem(7, Item::get(41,  0, 1)->setCustomName("§aTurn ON"));
        }

        $inv->setItem(8, Item::get(102, 0, 1));

        // ── Row 1: Tier info + Upgrade button ────────────────────────

        for ($i = 9; $i <= 17; $i++) $inv->setItem($i, Item::get(102, 0, 1));

        // Tier info (diamond item = cosmetic only)
        $inv->setItem(11, Item::get(264, 0, 1)->setCustomName(
            "§eTier Info\n" .
            "§7Current: §f" . $tierLbl . "\n" .
            "§7Multiplier: §a×" . $multi . "\n" .
            "§7Fuel: §fEmeralds (right-click spawner)\n" .
            "§7Your gems: §b" . $gems
        ));

        // Upgrade button (emerald item)
        if ($cost === -1) {
            $inv->setItem(12, Item::get(388, 0, 1)->setCustomName(
                "§6✦ MAX TIER §7(" . $tierLbl . ")\n§7Drop speed: §a×" . $multi
            ));
        } else {
            $nextTierLbl  = Main::$tierNames[$tier + 1] ?? ("Tier " . ($tier + 1));
            $nextMulti    = Main::$tierMultipliers[$tier + 1] ?? ($multi * 2);
            $canAfford    = ($gems >= $cost) ? "§a" : "§c";
            $inv->setItem(12, Item::get(388, 0, 1)->setCustomName(
                "§aUpgrade to " . $nextTierLbl . "\n" .
                "§7Cost: " . $canAfford . $cost . " §7gems (ZEconomy)\n" .
                "§7Your gems: " . $canAfford . $gems . "\n" .
                "§7New rate: §a×" . $nextMulti
            ));
        }

        // Tier progress bar (slots 15-17: coloured glass)
        for ($t = 1; $t <= $maxTier; $t++) {
            $slot = 13 + $t; // slots 14-18
            if ($slot > 17) break;
            if ($t <= $tier) {
                $inv->setItem($slot, Item::get(95, 5, 1)->setCustomName("§a● Tier {$t}")); // lime glass
            } else {
                $inv->setItem($slot, Item::get(95, 14, 1)->setCustomName("§7○ Tier {$t}")); // red glass
            }
        }

        // ── Row 2: Collect money + stats ─────────────────────────────

        for ($i = 18; $i <= 26; $i++) $inv->setItem($i, Item::get(102, 0, 1));

        $typeKey  = $spawner["type"] . ":" . $spawner["typeMeta"];
        $tinfo    = $this->main->getTypeInfo($typeKey);
        $stored   = $this->main->getStorageTotal($spawner);
        $capacity = $this->main->getStorageCap($spawner);
        $perMin   = round((60 / max(1, (float)$tinfo["interval"])) * $multi * max(1, (int)$spawner["count"]), 1);

        $inv->setItem(22, Item::get(54, 0, 1)->setCustomName("§aCollect Drops"));

        $lines = $this->main->describeStorage($spawner, 5);
        $inv->setItem(23, Item::get(339, 0, 1)->setCustomName(
            "§eStored: §6" . $stored . "§7/" . $capacity . ($stored >= $capacity ? " §c(FULL - paused)" : "") . "\n" .
            (empty($lines) ? "§7(nothing yet)" : implode("\n", $lines)) . "\n" .
            "§7Makes: §f" . $this->main->describeDrops($tinfo) . "\n" .
            "§7Count: §f" . $spawner["count"] . "§7 spawner(s)\n" .
            "§7Speed: §a~" . $perMin . " §7cycles/min"
        ));

        $who->dataPacket($pk2);
        parent::onOpen($who);
        $this->sendContents($who);
    }

    public function onClose(Player $who) {
        $menu = $this->menu;
        $name = strtolower($who->getName());

        $pk          = new UpdateBlockPacket();
        $pk->x       = $menu->x; $pk->y = $menu->y; $pk->z = $menu->z;
        $pk->blockId = $who->getLevel()->getBlockIdAt($menu->x, $menu->y, $menu->z);
        $pk->blockData = $who->getLevel()->getBlockDataAt($menu->x, $menu->y, $menu->z);
        $pk->flags   = UpdateBlockPacket::FLAG_ALL;

        unset($this->main->invs[$name], $this->main->inv[$name]);

        $who->dataPacket($pk);
        usleep(150000);
        parent::onClose($who);
    }
}
