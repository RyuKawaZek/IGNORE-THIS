<?php


namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;

class ClearChatCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("clearchat", "Clear the chat", "/clearchat", ["cc", "ccp", "ccme"]);
        $this->setPermission("stafftools.command.clearchat");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        switch (strtolower($label)) {
            case "clearchat":
            case "cc":
                if (!$sender->hasPermission("stafftools.command.clearchat")) {
                    $sender->sendMessage($this->plugin->getMessage("no-permission"));
                    return true;
                }
                foreach ($this->plugin->getServer()->getOnlinePlayers() as $player) {
                    $this->clearChat($player);
                }
                $this->plugin->getServer()->broadcastMessage(
                    $this->plugin->getMessage("chat-cleared-global", ["player" => $sender->getName()])
                );
                break;

            case "ccp":
                if (!$sender->hasPermission("stafftools.command.clearchat")) {
                    $sender->sendMessage($this->plugin->getMessage("no-permission"));
                    return true;
                }
                if (count($args) < 1) {
                    $sender->sendMessage($this->plugin->getMessage("clearchat-usage-ccp"));
                    return true;
                }
                $target = $this->plugin->getServer()->getPlayer($args[0]);
                if ($target instanceof Player) {
                    $this->clearChat($target);
                    $sender->sendMessage($this->plugin->getMessage("chat-cleared-player-sender", [
                        "player" => $target->getName()
                    ]));
                    $target->sendMessage($this->plugin->getMessage("chat-cleared-player-target", [
                        "player" => $sender->getName()
                    ]));
                } else {
                    $sender->sendMessage($this->plugin->getMessage("not-found", ["player" => $args[0]]));
                }
                break;

            case "ccme":
                if ($sender instanceof Player) {
                    $this->clearChat($sender);
                    $sender->sendMessage($this->plugin->getMessage("chat-cleared-self"));
                } else {
                    $sender->sendMessage($this->plugin->getMessage("in-game-only"));
                }
                break;

            default:
                $sender->sendMessage($this->plugin->getMessage("clearchat-usage"));
                break;
        }
        return true;
    }

    private function clearChat(Player $player) {
        for ($i = 0; $i < 100; $i++) {
            $player->sendMessage(" ");
        }
    }
}