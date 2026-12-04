<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;
use stafftools\utils\TimeUtils;

/**
 * /freeze <player> [reason]        -> permanent freeze
 * /freeze <player> [reason] <time> -> temporary freeze (e.g. 10m, 1h)
 */
class FreezeCommand extends Command {

    use TimeUtils;

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("freeze", "Freeze a player", "/freeze <player> [reason] [time]");
        $this->setPermission("stafftools.command.freeze");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("freeze-usage"));
            return true;
        }

        $target = $this->getPlayerByPrefix(strtolower(array_shift($args)));

        if (!$target instanceof Player) {
            $sender->sendMessage($this->plugin->getMessage("not-found", ["player" => isset($args[0]) ? $args[0] : "?"]));
            return true;
        }

        $name     = $target->getName();
        $nameLow  = strtolower($name);
        $punisher = $sender instanceof Player ? $sender->getName() : "Console";

        $exceptions = array_map("strtolower", $this->plugin->exceptions->get("exceptions", []));
        if (in_array($nameLow, $exceptions)) {
            $sender->sendMessage($this->plugin->getMessage("exception-msg", ["player" => $name]));
            return true;
        }

        if (isset($this->plugin->frozen[$nameLow])) {
            $sender->sendMessage($this->plugin->getMessage("already-frozen", ["player" => $name]));
            return true;
        }

        // Check if last arg is a duration
        $lastArg  = end($args);
        $duration = ($lastArg !== false && preg_match('/^\d+[dhms]/', $lastArg))
            ? $this->parseDuration($lastArg) : 0;

        if ($duration > 0) array_pop($args);

        $reason = count($args) > 0
            ? implode(" ", $args)
            : $this->plugin->getMessage("no-reason");

        if ($duration > 0) {
            $this->plugin->frozen[$nameLow] = ["expires" => time() + $duration, "reason" => $reason];
            $formattedTime = $this->formatDuration($duration);

            $sender->sendMessage($this->plugin->getMessage("freeze-success-temp", [
                "player" => $name,
                "time"   => $formattedTime,
            ]));
            $target->sendMessage($this->plugin->getMessage("freeze-target-temp", [
                "punisher" => $punisher,
                "reason"   => $reason,
                "time"     => $formattedTime,
            ]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("freeze-broadcast-temp", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                    "time"     => $formattedTime,
                ])
            );

            $this->plugin->sendWebhook("tempfreeze", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
                "time"     => $formattedTime,
            ]);
        } else {
            $this->plugin->frozen[$nameLow] = ["expires" => null, "reason" => $reason];

            $sender->sendMessage($this->plugin->getMessage("freeze-success", ["player" => $name]));
            $target->sendMessage($this->plugin->getMessage("freeze-target", [
                "punisher" => $punisher,
                "reason"   => $reason,
            ]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("freeze-broadcast", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                ])
            );

            $this->plugin->sendWebhook("freeze", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
            ]);
        }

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
