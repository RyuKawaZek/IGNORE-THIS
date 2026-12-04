<?php


namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class StaffToolsCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("stafftools", "Show staff tools help", "/stafftools [help]");
        $this->setPermission("stafftools.command.stafftools");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (empty($args)) {
            $sender->sendMessage($this->plugin->getMessage("stafftools-commands"));
            return true;
        }

        if (strtolower($args[0]) === "help") {
            $sender->sendMessage($this->plugin->getMessage("stafftools-help"));
            return true;
        }

        $sender->sendMessage($this->plugin->getMessage("stafftools-help"));
        return true;
    }
}