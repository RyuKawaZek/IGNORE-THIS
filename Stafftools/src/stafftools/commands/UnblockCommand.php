<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class UnblockCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("unblock", "Unblock a player from using commands", "/unblock <player>");
        $this->setPermission("stafftools.command.unblock");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("unblock-usage"));
            return true;
        }

        $target = strtolower($args[0]);
        $found  = false;

        if ($this->plugin->blocks->exists($target)) {
            $this->plugin->blocks->remove($target);
            $found = true;
        }

        if (!$found) {
            foreach ($this->plugin->blocks->getAll() as $key => $data) {
                if (is_array($data) && strtolower($data["name"] ?? "") === $target) {
                    $this->plugin->blocks->remove($key);
                    $found = true;
                    break;
                }
            }
        }

        if ($found) {
            $this->plugin->blocks->save();
            $sender->sendMessage($this->plugin->getMessage("unblock-success", ["player" => $target]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("unblock-broadcast", [
                    "player" => $target,
                    "staff"  => $sender->getName(),
                ])
            );
            $this->plugin->sendWebhook("unblock", [
                "player" => $target,
                "staff"  => $sender->getName(),
            ]);
        } else {
            $sender->sendMessage($this->plugin->getMessage("unblock-notfound", ["player" => $target]));
        }

        return true;
    }
}
