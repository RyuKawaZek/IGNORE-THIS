<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class UnmuteCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("unmute", "Unmute a player", "/unmute <player>");
        $this->setPermission("stafftools.command.unmute");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("unmute-usage"));
            return true;
        }

        $target = strtolower($args[0]);
        $found  = false;

        if ($this->plugin->mutes->exists($target)) {
            $this->plugin->mutes->remove($target);
            $found = true;
        }

        if (!$found) {
            foreach ($this->plugin->mutes->getAll() as $key => $data) {
                if (is_array($data) && strtolower($data["name"] ?? "") === $target) {
                    $this->plugin->mutes->remove($key);
                    $found = true;
                    break;
                }
            }
        }

        if ($found) {
            $this->plugin->mutes->save();
            $sender->sendMessage($this->plugin->getMessage("unmute-success", ["player" => $target]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("unmute-broadcast", [
                    "player" => $target,
                    "staff"  => $sender->getName(),
                ])
            );
            $this->plugin->sendWebhook("unmute", [
                "player" => $target,
                "staff"  => $sender->getName(),
            ]);
        } else {
            $sender->sendMessage($this->plugin->getMessage("unmute-notfound", ["player" => $target]));
        }

        return true;
    }
}
