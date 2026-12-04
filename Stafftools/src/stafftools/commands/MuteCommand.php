<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;
use stafftools\utils\TimeUtils;

/**
 * /mute <player> <reason>         -> permanent mute
 * /mute <player> <reason> <time>  -> temporary mute (e.g. 1d, 2h30m)
 *
 * Time is always the LAST argument so reasons can contain spaces.
 */
class MuteCommand extends Command {

    use TimeUtils;

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct(
            "mute",
            "Mute a player permanently or temporarily",
            "/mute <player> [reason] [time]"
        );
        $this->setPermission("stafftools.command.mute");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("mute-usage"));
            return true;
        }

        $inputName = strtolower(array_shift($args));
        $target    = $this->plugin->getServer()->getPlayer($inputName);

        if (!$target instanceof Player) {
            $sender->sendMessage($this->plugin->getMessage("not-found", ["player" => $inputName]));
            return true;
        }

        $name     = $target->getName();
        $nameLow  = strtolower($name);
        $punisher = $sender instanceof Player ? $sender->getName() : "Console";

        // Check exception list
        $exceptions = $this->plugin->exceptions->get("exceptions", []);
        if (in_array($nameLow, array_map("strtolower", $exceptions))) {
            $sender->sendMessage($this->plugin->getMessage("exception-msg", ["player" => $name]));
            return true;
        }

        // Check already muted
        if ($this->plugin->mutes->exists($nameLow)) {
            $sender->sendMessage($this->plugin->getMessage("already-muted", ["player" => $name]));
            return true;
        }

        // Determine if last arg is a duration
        $lastArg  = end($args);
        $duration = preg_match('/^\d+[dhms]/', $lastArg) ? $this->parseDuration($lastArg) : 0;

        if ($duration > 0) {
            array_pop($args);
        }

        $reason = implode(" ", $args);
        if ($reason === "") {
            $reason = $this->plugin->getMessage("no-reason");
        }

        $date = date("Y-m-d H:i:s");

        if ($duration > 0) {
            // Temporary mute
            $this->plugin->mutes->set($nameLow, [
                "name"     => $name,
                "punisher" => $punisher,
                "date"     => $date,
                "reason"   => $reason,
                "expires"  => time() + $duration,
            ]);
            $this->plugin->mutes->save();

            $formattedTime = $this->formatDuration($duration);

            $target->sendMessage($this->plugin->getMessage("tempmute-msg", [
                "reason"   => $reason,
                "punisher" => $punisher,
                "time"     => $formattedTime,
            ]));

            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("tempmute-broadcast", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                    "time"     => $formattedTime,
                ])
            );

            $this->plugin->sendWebhook("tempmute", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
                "time"     => $formattedTime,
                "date"     => $date,
            ]);

        } else {
            // Permanent mute
            $this->plugin->mutes->set($nameLow, [
                "name"     => $name,
                "punisher" => $punisher,
                "date"     => $date,
                "reason"   => $reason,
            ]);
            $this->plugin->mutes->save();

            $target->sendMessage($this->plugin->getMessage("muted-msg", [
                "punisher" => $punisher,
                "reason"   => $reason,
            ]));

            $sender->sendMessage($this->plugin->getMessage("mute-success", [
                "player" => $name,
                "reason" => $reason,
            ]));

            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("mute-broadcast", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                ])
            );

            $this->plugin->sendWebhook("mute", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
                "date"     => $date,
            ]);
        }

        return true;
    }
}
