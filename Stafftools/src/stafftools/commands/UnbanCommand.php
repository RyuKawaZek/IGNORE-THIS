<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class UnbanCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("unban", "Unban a player", "/unban <player>");
        $this->setPermission("stafftools.command.unban");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("unban-usage"));
            return true;
        }

        $target = strtolower($args[0]);
        $found  = false;

        // Direct key lookup
        if ($this->plugin->bans->exists($target)) {
            $this->plugin->bans->remove($target);
            $found = true;
        }

        // Fallback: match by stored name in case key differs
        if (!$found) {
            foreach ($this->plugin->bans->getAll() as $key => $data) {
                if (is_array($data) && strtolower($data["name"] ?? "") === $target) {
                    $this->plugin->bans->remove($key);
                    $found = true;
                    break;
                }
            }
        }

        if ($found) {
            $this->plugin->bans->save();
            $sender->sendMessage($this->plugin->getMessage("unban-success", ["player" => $target]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("unban-broadcast", [
                    "player" => $target,
                    "staff"  => $sender->getName(),
                ])
            );
            $this->plugin->sendWebhook("unban", [
                "player" => $target,
                "staff"  => $sender->getName(),
            ]);
        } else {
            $sender->sendMessage($this->plugin->getMessage("unban-notfound", ["player" => $target]));
        }

        return true;
    }
}
