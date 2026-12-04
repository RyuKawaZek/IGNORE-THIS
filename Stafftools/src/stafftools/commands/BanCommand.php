<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;
use stafftools\utils\TimeUtils;

/**
 * /ban <player> <reason>         -> permanent ban
 * /ban <player> <reason> <time>  -> temporary ban (e.g. 1d, 2h30m)
 *
 * Time is always the LAST argument so reasons can contain spaces.
 * If the last arg matches the duration pattern it is treated as a time,
 * otherwise the whole trailing text is treated as the reason.
 */
class BanCommand extends Command {

    use TimeUtils;

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct(
            "ban",
            "Ban a player permanently or temporarily",
            "/ban <player> [reason] [time]"
        );
        $this->setPermission("stafftools.command.ban");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("ban-usage"));
            return true;
        }

        $inputName = strtolower(array_shift($args));
        $target    = $this->getPlayerByPrefix($inputName);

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

        // Check already banned
        if ($this->plugin->bans->exists($nameLow)) {
            $sender->sendMessage($this->plugin->getMessage("already-banned", ["player" => $name]));
            return true;
        }

        // Determine if the last arg is a duration
        $lastArg  = end($args);
        $duration = preg_match('/^\d+[dhms]/', $lastArg) ? $this->parseDuration($lastArg) : 0;

        if ($duration > 0) {
            array_pop($args); // Remove time from reason
        }

        $reason = implode(" ", $args);
        if ($reason === "") {
            $reason = $this->plugin->getMessage("no-reason");
        }

        $date = date("Y-m-d H:i:s");

        if ($duration > 0) {
            // Temporary ban
            $expires = time() + $duration;

            $this->plugin->bans->set($nameLow, [
                "name"     => $name,
                "cid"      => $target->getClientId(),
                "ip"       => $target->getAddress(),
                "punisher" => $punisher,
                "date"     => $date,
                "reason"   => $reason,
                "expires"  => $expires,
            ]);
            $this->plugin->bans->save();

            $formattedTime = $this->formatDuration($duration);

            $kickMsg = $this->plugin->getMessage("tempban-msg", [
                "reason"   => $reason,
                "punisher" => $punisher,
                "time"     => $formattedTime,
            ]);
            $target->kick($kickMsg, false);

            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("tempban-broadcast", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                    "time"     => $formattedTime,
                ])
            );

            $this->plugin->sendWebhook("tempban", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
                "time"     => $formattedTime,
                "date"     => $date,
            ]);

        } else {
            // Permanent ban
            $this->plugin->bans->set($nameLow, [
                "name"     => $name,
                "cid"      => $target->getClientId(),
                "ip"       => $target->getAddress(),
                "punisher" => $punisher,
                "date"     => $date,
                "reason"   => $reason,
            ]);
            $this->plugin->bans->save();

            $kickMsg = $this->plugin->getMessage("ban-msg", [
                "reason"   => $reason,
                "punisher" => $punisher,
            ]);
            $target->kick($kickMsg, false);

            $this->plugin->getServer()->broadcastMessage(
                $this->plugin->getMessage("broadcast-msg", [
                    "player"   => $name,
                    "punisher" => $punisher,
                    "reason"   => $reason,
                ])
            );

            $this->plugin->sendWebhook("ban", [
                "player"   => $name,
                "punisher" => $punisher,
                "reason"   => $reason,
                "date"     => $date,
            ]);
        }

        return true;
    }

    private function getPlayerByPrefix($prefix) {
        $prefix = strtolower($prefix);
        foreach ($this->plugin->getServer()->getOnlinePlayers() as $player) {
            if (strpos(strtolower($player->getName()), $prefix) === 0) {
                return $player;
            }
        }
        return null;
    }
}
