<?php


namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class AliasCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("alias", "Manage command aliases", "/alias <cmd> <add|del|list> [alias]");
        $this->setPermission("stafftools.command.use");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 2) {
            $sender->sendMessage($this->plugin->getMessage("alias-usage"));
            return true;
        }

        $commandName = strtolower(array_shift($args));
        $action = strtolower(array_shift($args));
        $aliasFile = $this->plugin->getDataFolder() . "aliases.yml";
        $aliases = file_exists($aliasFile) ? yaml_parse_file($aliasFile) : [];

        $cmdMap = $this->plugin->getServer()->getCommandMap();
        $cmd = $cmdMap->getCommand($commandName);
        if ($cmd === null) {
            $sender->sendMessage(str_replace("{cmd}", $commandName, $this->plugin->getMessage("alias-not-found")));
            return true;
        }

        switch ($action) {
            case "add":
                if (empty($args)) {
                    $sender->sendMessage($this->plugin->getMessage("alias-usage"));
                    return true;
                }
                $alias = strtolower($args[0]);
                if (!isset($aliases[$commandName])) $aliases[$commandName] = [];
                if (!in_array($alias, $aliases[$commandName])) {
                    $aliases[$commandName][] = $alias;
                    yaml_emit_file($aliasFile, $aliases);
                    $cmdMap->register($alias, $cmd);
                    $sender->sendMessage(str_replace(
                        ["{alias}", "{cmd}"],
                        [$alias, $commandName],
                        $this->plugin->getMessage("alias-added")
                    ));
                }
                break;

            case "del":
                if (empty($args)) {
                    $sender->sendMessage($this->plugin->getMessage("alias-usage"));
                    return true;
                }
                $alias = strtolower($args[0]);
                if (isset($aliases[$commandName]) && in_array($alias, $aliases[$commandName])) {
                    $aliases[$commandName] = array_diff($aliases[$commandName], [$alias]);
                    yaml_emit_file($aliasFile, $aliases);
                    $sender->sendMessage(str_replace(
                        ["{alias}", "{cmd}"],
                        [$alias, $commandName],
                        $this->plugin->getMessage("alias-deleted")
                    ));
                }
                break;

            case "list":
                if (!isset($aliases[$commandName]) || empty($aliases[$commandName])) {
                    $sender->sendMessage(str_replace("{cmd}", $commandName, $this->plugin->getMessage("alias-none")));
                    return true;
                }
                $aliasList = implode(", ", $aliases[$commandName]);
                $sender->sendMessage(str_replace(
                    ["{cmd}", "{aliases}"],
                    [$commandName, $aliasList],
                    $this->plugin->getMessage("alias-list")
                ));
                break;

            default:
                $sender->sendMessage($this->plugin->getMessage("alias-usage"));
                break;
        }

        return true;
    }
}