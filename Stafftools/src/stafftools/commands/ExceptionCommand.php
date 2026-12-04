<?php


namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class ExceptionCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("exception", "Manage punishment exceptions", "/exception <add|remove|list> <player>");
        $this->setPermission("stafftools.command.exception");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if(!$this->testPermission($sender)) {
            return true;
        }

        if(count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("exception-usage"));
            return true;
        }

        $sub = strtolower(array_shift($args));
        $exceptions = $this->plugin->exceptions->get("exceptions", []);

        switch($sub) {
            case "add":
                if(count($args) < 1) {
                    $sender->sendMessage($this->plugin->getMessage("exception-usage"));
                    return true;
                }
                $player = strtolower($args[0]);

                if(in_array($player, array_map("strtolower", $exceptions))) {
                    $sender->sendMessage(str_replace("{player}", $player, $this->plugin->getMessage("exception-already")));
                    return true;
                }

                $exceptions[] = $player;
                $this->plugin->exceptions->set("exceptions", $exceptions);
                $this->plugin->exceptions->save();

                $sender->sendMessage(str_replace("{player}", $player, $this->plugin->getMessage("exception-added")));
                break;

            case "remove":
                if(count($args) < 1) {
                    $sender->sendMessage($this->plugin->getMessage("exception-usage"));
                    return true;
                }
                $player = strtolower($args[0]);

                if(!in_array($player, array_map("strtolower", $exceptions))) {
                    $sender->sendMessage(str_replace("{player}", $player, $this->plugin->getMessage("exception-notfound")));
                    return true;
                }

                $exceptions = array_filter($exceptions, function($p) use ($player) {
                    return strtolower($p) !== $player;
                });

                $this->plugin->exceptions->set("exceptions", array_values($exceptions));
                $this->plugin->exceptions->save();

                $sender->sendMessage(str_replace("{player}", $player, $this->plugin->getMessage("exception-removed")));
                break;

            case "list":
                if(empty($exceptions)) {
                    $sender->sendMessage($this->plugin->getMessage("exception-empty"));
                } else {
                    $list = implode(", ", $exceptions);
                    $msg = str_replace("{list}", $list, $this->plugin->getMessage("exception-list"));
                    $sender->sendMessage($msg);
                }
                break;

            default:
                $sender->sendMessage($this->plugin->getMessage("exception-usage"));
                break;
        }

        return true;
    }
}