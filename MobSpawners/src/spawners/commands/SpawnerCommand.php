<?php

namespace spawners\commands;

use spawners\Main;
use spawners\entity\SpawnerText;
use pocketmine\Player;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\item\Item;
use pocketmine\math\Vector3;

class SpawnerCommand extends Command {

    private $main;

    public function __construct(Main $main) {
        parent::__construct(
            "spawner",
            "MobSpawners plugin commands",
            "/spawner help",
            ["spawners"]
        );
        $this->setPermission("spawners.command");
        $this->main = $main;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) {
            $sender->sendMessage("§l§c»§r§f You don't have permission.");
            return false;
        }

        $sub = strtolower(isset($args[0]) ? $args[0] : "help");

        switch ($sub) {

            // ── Help ─────────────────────────────────────────────────
            case "help":
                $this->sendHelp($sender);
                break;

            // ── List ─────────────────────────────────────────────────
            case "list":
                if (!$sender instanceof Player) {
                    $target = isset($args[1]) ? $args[1] : null;
                    if ($target === null) { $sender->sendMessage("§l§b» §cUsage:§e /spawner list <player>"); return false; }
                    $resolved = $this->resolvePlayerName($target);
                    if ($resolved === null) { $sender->sendMessage("§l§c»§r No player found matching \"§e{$target}§r\"."); return false; }
                    $this->sendSpawnerList($sender, $resolved); break;
                }
                if (!isset($args[1]) || strtolower($args[1]) === "self") {
                    $this->sendSpawnerList($sender, strtolower($sender->getName())); break;
                }
                if (!$sender->hasPermission("spawners.list.others") && !$sender->hasPermission("spawners.op")) {
                    $sender->sendMessage("§l§c»§r§f No permission to view others' spawners."); return false;
                }
                $resolved = $this->resolvePlayerName($args[1]);
                if ($resolved === null) { $sender->sendMessage("§l§c»§r No player found."); return false; }
                $this->sendSpawnerList($sender, $resolved);
                break;

            // ── TP ───────────────────────────────────────────────────
            case "tp":
                if (!$sender instanceof Player) { $sender->sendMessage("§c Run in-game."); return false; }
                if (!isset($args[1])) { $sender->sendMessage("§l§b» §cUsage:§e /spawner tp <#>"); return false; }
                $index = (int)$args[1] - 1;
                $name  = strtolower($sender->getName());
                $all   = $this->main->getAllSpawnersForPlayer($name);
                $keys  = array_keys($all); $vals = array_values($all);
                if (!isset($keys[$index])) { $sender->sendMessage("§l§c»§r Spawner #" . ($index + 1) . " not found."); return false; }
                $data      = $vals[$index];
                $parts     = explode(":", $keys[$index]);
                $levelName = isset($parts[3]) ? $parts[3] : null;
                $level     = $levelName ? $this->main->getServer()->getLevelByName($levelName) : null;
                if ($level === null) { $sender->sendMessage("§l§c»§r World not loaded."); return false; }
                $sender->teleport(new Vector3((float)$data["x"] + 0.5, (float)$data["y"] + 1, (float)$data["z"] + 0.5), $level);
                $typeKey = $data["type"] . ":" . $data["typeMeta"];
                $info    = $this->main->spawners->exists($typeKey) ? $this->main->spawners->get($typeKey) : null;
                $sname   = ($info !== null) ? $info["name"] : "Spawner";
                $sender->sendMessage("§l§a»§r Teleported to §e{$sname} §f#" . ($index + 1) . " §8[§f{$levelName}§8]");
                break;

            // ── ON / OFF ─────────────────────────────────────────────
            case "on":
            case "off":
                if (!$sender instanceof Player) { $sender->sendMessage("§c Run in-game."); return false; }
                $enable = ($sub === "on");
                $name   = strtolower($sender->getName());
                if (!isset($args[1])) { $sender->sendMessage("§l§b» §cUsage:§e /spawner {$sub} <#|all>"); return false; }
                if (strtolower($args[1]) === "all") {
                    $this->toggleAll($sender, $name, $enable);
                } else {
                    $this->toggleByIndex($sender, $name, (int)$args[1] - 1, $enable);
                }
                break;

            // ── Remove ───────────────────────────────────────────────
            case "remove":
                if (!$sender instanceof Player) { $sender->sendMessage("§c Run in-game."); return false; }
                if (!isset($args[1])) { $sender->sendMessage("§l§b» §cUsage:§e /spawner remove <#>"); return false; }
                $this->removeByIndex($sender, strtolower($sender->getName()), (int)$args[1] - 1);
                break;

            // ── Member ───────────────────────────────────────────────
            case "member":
                if (!$sender instanceof Player) { $sender->sendMessage("§c Run in-game."); return false; }
                $action = isset($args[1]) ? strtolower($args[1]) : null;
                $name   = strtolower($sender->getName());
                if (!in_array($action, ["add", "del", "list"])) {
                    $sender->sendMessage("§l§b» §cUsage:§e /spawner member <add|del|list> [#] [player]"); return false;
                }
                if ($action === "list") {
                    $this->memberList($sender, $name, isset($args[2]) ? (int)$args[2] - 1 : null); break;
                }
                if (!isset($args[2]) || !isset($args[3])) {
                    $sender->sendMessage("§l§b» §cUsage:§e /spawner member {$action} <#> <player>"); return false;
                }
                $this->memberAddDel($sender, $name, (int)$args[2] - 1, strtolower($args[3]), $action);
                break;

            // ── Give (admin) ─────────────────────────────────────────
            // Usage: /spawner give <player> <spawnerType#> [count]
            // spawnerType is 1-based index from spawners.yml
            case "give":
                if (!$sender->hasPermission("spawners.admin")) {
                    $sender->sendMessage("§l§c»§r§f No permission."); return false;
                }
                if (!isset($args[1]) || !isset($args[2])) {
                    $sender->sendMessage("§l§b» §cUsage:§e /spawner give <player> <type#> [count]"); return false;
                }
                $resolved = $this->resolvePlayerName($args[1]);
                if ($resolved === null) { $sender->sendMessage("§l§c»§r Player not found."); return false; }
                $target = $this->main->getServer()->getPlayer($resolved);
                if ($target === null) { $sender->sendMessage("§l§c»§r Player must be online."); return false; }
                $typeIndex = (int)$args[2] - 1;
                $count     = isset($args[3]) ? max(1, (int)$args[3]) : 1;
                $allTypes  = array_keys($this->main->spawners->getAll());
                if (!isset($allTypes[$typeIndex])) { $sender->sendMessage("§l§c»§r Spawner type not found."); return false; }
                $typeKey   = $allTypes[$typeIndex];
                $parts     = explode(":", $typeKey);
                $id        = (int)$parts[0]; $meta = (int)($parts[1] ?? 0);
                $target->getInventory()->addItem($this->main->makeSpawnerItem($id, $meta, $count));
                $info  = $this->main->spawners->get($typeKey);
                $sname = ($info !== null) ? $info["name"] : "Spawner";
                $sender->sendMessage("§l§a»§r Gave §e{$count}§f× §f{$sname}§f to §e{$target->getName()}§f.");
                $target->sendMessage("§l§a»§r You received §e{$count}§f× §f{$sname}§f from §e" . $sender->getName() . "§f.");
                break;

            // ── Upgrade (admin shortcut or player shortcut) ───────────
            // Usage: /spawner upgrade [#]  — upgrades your own spawner by index
            case "upgrade":
                if (!$sender instanceof Player) { $sender->sendMessage("§c Run in-game."); return false; }
                $name  = strtolower($sender->getName());
                $index = isset($args[1]) ? (int)$args[1] - 1 : 0;
                $this->upgradeByIndex($sender, $name, $index);
                break;

            // ── Gems ────────────────────────────────────────────────
            // Usage: /spawner gems — shows your ZEconomy gem balance
            case "gems":
                if (!$sender instanceof Player) { $sender->sendMessage("§c Run in-game."); return false; }
                $gems = $this->main->getGems(strtolower($sender->getName()));
                $sender->sendMessage("§l§a»§r Your gem balance: §b{$gems} gems §7(§fused for spawner upgrades§7)");
                break;

            // ── Info ─────────────────────────────────────────────────
            // /spawner info — lists all spawner types and their tier multipliers
            case "info":
                $this->sendTypeList($sender);
                break;

            default:
                $this->sendHelp($sender); break;
        }
        return true;
    }

    // ---------------------------------------------------------------
    // Help
    // ---------------------------------------------------------------

    private function sendHelp(CommandSender $sender) {
        $sender->sendMessage(
            "§8§m----§r §9§lMobSpawners Help§r §8§m----\n" .
            "§e/spawner list §8[§7player§8] §7- List spawners\n" .
            "§e/spawner tp §8<§7#§8> §7- Teleport to spawner\n" .
            "§e/spawner on§8|§eoff §8<§7#§8|§7all§8> §7- Toggle spawner\n" .
            "§e/spawner remove §8<§7#§8> §7- Remove a spawner\n" .
            "§e/spawner upgrade §8[§7#§8] §7- Upgrade via gems\n" .
            "§e/spawner gems §7- Check gem balance\n" .
            "§e/spawner member list §8[§7#§8] §7- Show members\n" .
            "§e/spawner member add§8/§edel §8<§7#§8> <§7player§8>\n" .
            "§e/spawner info §7- Spawner type list\n" .
            "§e/spawner give §8<§7player§8> <§7type#§8> [§7count§8] §7- §cAdmin\n" .
            "§7Fuel: §fright-click spawner with §bemerald\n" .
            "§7Upgrade: §bGUI or §e/spawner upgrade §7costs §bZEconomy gems\n" .
            "§8§m--------------------"
        );
    }

    // ---------------------------------------------------------------
    // List spawners
    // ---------------------------------------------------------------

    private function sendSpawnerList(CommandSender $sender, $targetName) {
        $list = $this->main->getAllSpawnersForPlayer($targetName);
        if (empty($list)) { $sender->sendMessage("§l§c»§r §f" . ucfirst($targetName) . " has no spawners."); return; }

        $isOwn = ($sender instanceof Player) && strtolower($sender->getName()) === $targetName;
        $sender->sendMessage("§8§m----§r " . ($isOwn ? "§9§lYour Spawners" : "§9§lSpawners of §f" . ucfirst($targetName)) . " §8§m----");

        $i = 1;
        foreach ($list as $posKey => $data) {
            $typeKey = $data["type"] . ":" . $data["typeMeta"];
            $info    = $this->main->spawners->exists($typeKey) ? $this->main->spawners->get($typeKey) : null;
            $sname   = ($info !== null) ? $info["name"] : "§7Unknown";
            $tier    = isset($data["tier"]) ? (int)$data["tier"] : 1;
            $tierLbl = Main::$tierNames[$tier] ?? "T" . $tier;
            $multi   = Main::$tierMultipliers[$tier] ?? 1;
            $status  = !empty($data["enable"]) ? "§aON" : "§cOFF";
            $parts   = explode(":", $posKey);
            $world   = isset($parts[3]) ? $parts[3] : "?";
            $min     = (int)floor($data["timer"] / 60); $sec = (int)$data["timer"] % 60;
            $sender->sendMessage(
                "§7#{$i} §f{$sname} {$tierLbl} §8(§7×" . $multi . " | x" . $data["count"] . "§8) | {$status} | " .
                "§7Fuel: §f{$min}m{$sec}s §8| §7{$data["x"]},{$data["y"]},{$data["z"]} §8[§f{$world}§8]"
            );
            $i++;
        }

        $limit = ($sender instanceof Player) ? $this->main->getLimit($sender) : "?";
        $sender->sendMessage("§8§m----§r §7Total: §f" . count($list) . " §7| Limit: §f{$limit} §8§m----");
    }

    // ---------------------------------------------------------------
    // Toggle helpers
    // ---------------------------------------------------------------

    private function toggleByIndex(Player $sender, $name, $index, $enable) {
        $all  = $this->main->getAllSpawnersForPlayer($name);
        $keys = array_keys($all);
        if (!isset($keys[$index])) { $sender->sendMessage("§l§c»§r Spawner #" . ($index + 1) . " not found."); return; }
        $posKey  = $keys[$index];
        $spawner = $this->main->getSpawnerByKey($posKey);
        if ($spawner === null) return;
        if ($enable && (int)($spawner["timer"] ?? 0) <= 0) {
            $sender->sendMessage("§l§c»§r Spawner #" . ($index + 1) . " has no fuel!"); return;
        }
        $spawner["enable"] = $enable;
        $this->main->setSpawnerByKey($posKey, $spawner);
        $sender->sendMessage("§l§a»§r Spawner #" . ($index + 1) . " turned " . ($enable ? "§aON" : "§cOFF") . "§r.");
    }

    private function toggleAll(Player $sender, $name, $enable) {
        $all = $this->main->getAllSpawnersForPlayer($name);
        if (empty($all)) { $sender->sendMessage("§l§c»§r You have no spawners."); return; }
        $done = 0; $skipped = 0;
        foreach ($all as $posKey => $data) {
            if ($enable && (int)($data["timer"] ?? 0) <= 0) { $skipped++; continue; }
            $data["enable"] = $enable;
            $this->main->setSpawnerByKey($posKey, $data);
            $done++;
        }
        $sender->sendMessage("§l§a»§r Turned " . ($enable ? "§aON" : "§cOFF") . "§r §f{$done} spawner(s)." . ($skipped ? " §7({$skipped} skipped — no fuel)" : ""));
    }

    // ---------------------------------------------------------------
    // Remove
    // ---------------------------------------------------------------

    private function removeByIndex(Player $sender, $name, $index) {
        $all  = $this->main->getAllSpawnersForPlayer($name);
        $keys = array_keys($all); $vals = array_values($all);
        if (!isset($keys[$index])) { $sender->sendMessage("§l§c»§r Spawner #" . ($index + 1) . " not found."); return; }
        $posKey  = $keys[$index];
        $spawner = $this->main->getSpawnerByKey($posKey);
        if ($spawner === null) return;

        $parts = explode(":", $posKey);
        $level = isset($parts[3]) ? $this->main->getServer()->getLevelByName($parts[3]) : null;

        if ($level !== null) {
            $pos = new Vector3((float)$spawner["x"], (float)$spawner["y"], (float)$spawner["z"]);
            $level->dropItem($pos, $this->main->makeSpawnerItem((int)$spawner["type"], (int)$spawner["typeMeta"], (int)($spawner["count"] ?? 1)));
            $fuelDrop = max(0, (int)($spawner["fuels"] ?? 0) - 1);
            if ($fuelDrop > 0) $level->dropItem($pos, \pocketmine\item\Item::get(388, 0, $fuelDrop));
            $level->setBlock($pos, \pocketmine\block\Block::get(0));
            foreach ($level->getEntities() as $e) {
                if ($e instanceof SpawnerText && $e->x == ($spawner["x"] + 0.5) && $e->y == ($spawner["y"] + 0.3) && $e->z == ($spawner["z"] + 0.5)) $e->close();
            }
        }

        // 50% gem refund for upgrades
        $tier      = isset($spawner["tier"]) ? (int)$spawner["tier"] : 1;
        if ($tier > 1 && $this->main->economyType === "ZEconomy") {
            $costs  = $this->main->getConfig()->get("upgrade-costs", [1 => 0, 2 => 5, 3 => 15, 4 => 30, 5 => 60]);
            $spent  = 0;
            for ($t = 2; $t <= $tier; $t++) { $spent += isset($costs[$t]) ? (int)$costs[$t] : 0; }
            $refund = (int)floor($spent * 0.5);
            if ($refund > 0) {
                \Zeketsu\ZEconomy\EconomyAPI::getInstance()->addGems($sender->getName(), $refund);
                $sender->sendMessage("§l§a»§r Refunded §e{$refund}§f gems to your ZEconomy balance.");
            }
        }

        $this->main->payLegacyMoney($sender, $spawner);
        list($gave, $dropped) = $this->main->collectStorage($sender, $spawner, $sender->getLevel(), $sender);
        if ($gave + $dropped > 0) {
            $sender->sendMessage("§l§a»§r Collected §e" . ($gave + $dropped) . "§f stored drop(s)." . ($dropped > 0 ? " §7({$dropped} dropped at your feet - inventory full)" : ""));
        }

        $this->main->removeSpawnerByKey($posKey);
        $sender->sendMessage("§l§a»§r Spawner #" . ($index + 1) . " removed.");
    }

    // ---------------------------------------------------------------
    // Upgrade via command (ZEconomy gems)
    // ---------------------------------------------------------------

    private function upgradeByIndex(Player $sender, $name, $index) {
        $all  = $this->main->getAllSpawnersForPlayer($name);
        $keys = array_keys($all);
        if (!isset($keys[$index])) { $sender->sendMessage("§l§c»§r Spawner #" . ($index + 1) . " not found. Use /spawner list."); return; }
        $posKey  = $keys[$index];
        $spawner = $this->main->getSpawnerByKey($posKey);
        if ($spawner === null) return;

        $tier = isset($spawner["tier"]) ? (int)$spawner["tier"] : 1;
        $cost = $this->main->getUpgradeCost($tier);

        if ($cost === -1) { $sender->sendMessage("§cAlready at max tier!"); return; }

        if ($this->main->economyType !== "ZEconomy") {
            $sender->sendMessage("§cUpgrades require ZEconomy. Contact an admin."); return;
        }

        $gems = $this->main->getGems($name);
        if ($gems < $cost) {
            $sender->sendMessage("§cNeed §e{$cost}§c gems. You have §e{$gems}§c gems."); return;
        }

        if (!$this->main->deductGems($name, $cost)) {
            $sender->sendMessage("§cFailed to deduct gems. Please try again."); return;
        }

        $spawner["tier"] = $tier + 1;
        $this->main->setSpawnerByKey($posKey, $spawner);

        $newTier  = $tier + 1;
        $tierName = Main::$tierNames[$newTier] ?? ("Tier " . $newTier);
        $multi    = Main::$tierMultipliers[$newTier] ?? 1;
        $sender->sendMessage("§l§a»§r Spawner #" . ($index + 1) . " upgraded to §e{$tierName}§f! Drop speed: §a×{$multi}");
    }

    // ---------------------------------------------------------------
    // Member management
    // ---------------------------------------------------------------

    private function memberList(Player $sender, $name, $index) {
        $all = $this->main->getAllSpawnersForPlayer($name);
        if (empty($all)) { $sender->sendMessage("§l§c»§r You have no spawners."); return; }

        if ($index === null) {
            $i = 1;
            foreach ($all as $posKey => $data) {
                $members = isset($data["players"]) ? array_filter($data["players"], function($p) use ($name) { return $p !== $name; }) : [];
                $sender->sendMessage("§7#{$i} §8» " . (empty($members) ? "§7none" : "§f" . implode("§7, §f", array_values($members))));
                $i++;
            }
            return;
        }

        $keys = array_keys($all);
        if (!isset($keys[$index])) { $sender->sendMessage("§l§c»§r Spawner not found."); return; }
        $spawner = $this->main->getSpawnerByKey($keys[$index]);
        if ($spawner === null) return;
        $members = isset($spawner["players"]) ? array_filter($spawner["players"], function($p) use ($name) { return $p !== $name; }) : [];
        if (empty($members)) { $sender->sendMessage("§7No members."); return; }
        foreach (array_values($members) as $n => $m) {
            $online = $this->main->getServer()->getPlayer($m) !== null ? "§a●" : "§7●";
            $sender->sendMessage("§7" . ($n + 1) . ". {$online} §f" . ucfirst($m));
        }
    }

    private function memberAddDel(Player $sender, $name, $index, $targetName, $action) {
        $all  = $this->main->getAllSpawnersForPlayer($name);
        $keys = array_keys($all);
        if (!isset($keys[$index])) { $sender->sendMessage("§l§c»§r Spawner not found."); return; }
        $posKey  = $keys[$index];
        $spawner = $this->main->getSpawnerByKey($posKey);
        if ($spawner === null) return;

        if ($spawner["owner"] !== $name && !$sender->hasPermission("spawners.op")) {
            $sender->sendMessage("§l§c»§r Only the owner can manage members."); return;
        }
        if ($targetName === $name) { $sender->sendMessage("§l§c»§r Can't add/remove yourself."); return; }

        $resolved = $this->resolvePlayerName($targetName) ?? $targetName;
        $players  = $spawner["players"] ?? [];

        if ($action === "add") {
            if (in_array($resolved, $players)) { $sender->sendMessage("§l§c»§r Already a member."); return; }
            $players[] = $resolved;
            $spawner["players"] = $players;
            $this->main->setSpawnerByKey($posKey, $spawner);
            $sender->sendMessage("§l§a»§r Added §e" . ucfirst($resolved) . "§f.");
        } else {
            if (!in_array($resolved, $players)) { $sender->sendMessage("§l§c»§r Not a member."); return; }
            $spawner["players"] = array_values(array_filter($players, function($p) use ($resolved) { return $p !== $resolved; }));
            $this->main->setSpawnerByKey($posKey, $spawner);
            $sender->sendMessage("§l§a»§r Removed §e" . ucfirst($resolved) . "§f.");
        }
    }

    // ---------------------------------------------------------------
    // Info: list all spawner types
    // ---------------------------------------------------------------

    private function sendTypeList(CommandSender $sender) {
        $sender->sendMessage("§8§m----§r §9§lSpawner Types§r §8§m----");
        $i = 1;
        foreach ($this->main->spawners->getAll() as $typeKey => $info) {
            $parts = explode(":", $typeKey);
            $id    = $parts[0]; $meta = $parts[1] ?? 0;
            $ti = $this->main->getTypeInfo($typeKey);
            $sender->sendMessage("§7#{$i} §f" . $ti["name"] . " §8(§7" . $id . ":" . $meta . "§8) | §7Drops: §a" . $this->main->describeDrops($ti) . " §7every §e" . $ti["interval"] . "s");
            $i++;
        }
        $sender->sendMessage("§7Tier speed: §a×" . implode(" ×", Main::$tierMultipliers));
        $sender->sendMessage("§8§m--------------------");
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function resolvePlayerName($partial) {
        $partial = strtolower($partial);
        $online  = $this->main->getServer()->getPlayer($partial);
        if ($online !== null) return strtolower($online->getName());
        foreach ($this->main->getServer()->getOnlinePlayers() as $p) {
            if (strpos(strtolower($p->getName()), $partial) !== false) return strtolower($p->getName());
        }
        $dir = $this->main->getDataFolder() . "players/";
        if (is_dir($dir)) {
            $partialMatch = null;
            foreach (scandir($dir) as $file) {
                if (substr($file, -4) !== ".yml") continue;
                $n = strtolower(substr($file, 0, -4));
                if ($n === $partial) return $n;
                if ($partialMatch === null && strpos($n, $partial) !== false) $partialMatch = $n;
            }
            if ($partialMatch !== null) return $partialMatch;
        }
        return null;
    }
}
