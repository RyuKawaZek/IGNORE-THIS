<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;

class UnfreezeCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("unfreeze", "Unfreeze a player", "/unfreeze <player>");
        $this->setPermission("stafftools.command.unfreeze");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("unfreeze-usage"));
            return true;
        }

        $target = $this->getPlayerByPrefix(strtolower($args[0]));

        if (!$target instanceof Player) {
            $sender->sendMessage($this->plugin->getMessage("not-found", ["player" => $args[0]]));
            return true;
        }

        $nameLow = strtolower($target->getName());

        if (!isset($this->plugin->frozen[$nameLow])) {
            $sender->sendMessage($this->plugin->getMessage("not-frozen", ["player" => $target->getName()]));
            return true;
        }

        unset($this->plugin->frozen[$nameLow]);
        $sender->sendMessage($this->plugin->getMessage("unfreeze-success", ["player" => $target->getName()]));
        $target->sendMessage($this->plugin->getMessage("unfreeze-target"));
        $this->plugin->getServer()->broadcastMessage(
            $this->plugin->getMessage("unfreeze-broadcast", [
                "player" => $target->getName(),
                "staff"  => $sender->getName(),
            ])
        );

        $this->plugin->sendWebhook("unfreeze", [
            "player" => $target->getName(),
            "staff"  => $sender->getName(),
        ]);

        return true;
    }

    private function getPlayerByPrefix($prefix) {
        foreach ($this->plugin->getServer()->getOnlinePlayers() as $player) {
            if (strpos(strtolower($player->getName()), $prefix) === 0) {
                return $player;
            }
        }
        return null;
    }
}
