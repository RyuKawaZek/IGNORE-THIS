<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;
use stafftools\utils\TimeUtils;

/**
 * /block <player> [reason]        -> permanent command block
 * /block <player> [reason] <time> -> temporary command block (e.g. 30m, 1h)
 */
class BlockCommand extends Command {

    use TimeUtils;

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("block", "Block a player from using commands", "/block <player> [reason] [time]");
        $this->setPermission("stafftools.command.block");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("block-usage"));
            return true;
        }

        $target = $this->plugin->getServer()->getPlayer(array_shift($args));

        if (!$target instanceof Player) {
            $sender->sendMessage($this->plugin->getMessage("not-found", ["player" => isset($args[0]) ? $args[0] : "?"]));
            return true;
        }

        $name     = $target->getName();
        $nameLow  = strtolower($name);
        $punisher = $sender instanceof Player ? $sender->getName() : "Console";

        $exceptions = $this->plugin->exceptions->get("exceptions", []);
        if (in_array($nameLow, array_map("strtolower", $exceptions))) {
            $sender->sendMessage($this->plugin->getMessage("exception-msg", ["player" => $name]));
            return true;
        }

        if ($this->plugin->blocks->exists($nameLow)) {
            $sender->sendMessage($this->plugin->getMessage("already-blocked", ["player" => $name]));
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

        $entry = [
            "name"     => $name,
            "cid"      => $target->getClientId(),
            "ip"       => $target->getAddress(),
            "punisher" => $punisher,
            "date"     => date("Y-m-d H:i:s"),
            "reason"   => $reason,
        ];

        if ($duration > 0) {
            $entry["expires"] = time() + $duration;
            $formattedTime    = $this->formatDuration($duration);

            $this->plugin->blocks->set($nameLow, $entry);
            $this->plugin->blocks->save();

            $target->sendMessage($this->plugin->getMessage("block-msg-temp", [
                "punisher" => $punisher,
                "reason"   => $reason,
                "time"     => $formattedTime,
            ]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("block-broadcast-temp", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                    "time"     => $formattedTime,
                ])
            );

            $this->plugin->sendWebhook("tempblock", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
                "time"     => $formattedTime,
            ]);
        } else {
            $this->plugin->blocks->set($nameLow, $entry);
            $this->plugin->blocks->save();

            $target->sendMessage($this->plugin->getMessage("block-msg", [
                "punisher" => $punisher,
                "reason"   => $reason,
            ]));
            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("block-broadcast", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                ])
            );

            $this->plugin->sendWebhook("block", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
            ]);
        }

        return true;
    }
}
