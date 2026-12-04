<?php


namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;

class KickCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("kick", "Kick a player", "/kick <player> [reason]");
        $this->setPermission("stafftools.command.kick");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) {
            return true;
        }

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("kick-usage"));
            return true;
        }

        $targetName = strtolower($args[0]);
        $reason     = isset($args[1]) ? implode(" ", array_slice($args, 1)) : $this->plugin->getMessage("no-reason");

        $target = $this->plugin->getServer()->getPlayer($targetName);

        if ($target instanceof Player) {
            $name     = $target->getName();
            $punisher = $sender->getName();


            $exceptions = $this->plugin->exceptions->get("exceptions", []);
            if (in_array(strtolower($name), array_map("strtolower", $exceptions))) {
                $msg = $this->plugin->getMessage("exception-msg");
                $msg = str_replace("{player}", $name, $msg);
                $sender->sendMessage($msg);
                return true;
            }


            $kickMsg = $this->plugin->getMessage("kick-msg");
            $kickMsg = str_replace(
                ["{reason}", "{punisher}"],
                [$reason, $punisher],
                $kickMsg
            );
            $target->kick($kickMsg, false);


            $broadcast = $this->plugin->getMessage("kick-broadcast");
            $broadcast = str_replace(
                ["{player}", "{punisher}", "{reason}"],
                [$name, $punisher, $reason],
                $broadcast
            );
            $this->plugin->getServer()->broadcastMessage($broadcast);

            $this->plugin->sendWebhook("kick", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
            ]);

        } else {
            $msg = $this->plugin->getMessage("not-found");
            $msg = str_replace("{player}", $targetName, $msg);
            $sender->sendMessage($msg);
        }

        return true;
    }
}