<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class BanlistCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("banlist", "View list of banned players", "/banlist [page|search] [page]");
        $this->setPermission("stafftools.command.banlist");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        $search = null;
        $page = 1;

        if (isset($args[0])) {
            if (is_numeric($args[0]) && strpos($args[0], ".") === false) {
                $page = (int)$args[0];
            } else {
                $search = strtolower($args[0]);
                if (isset($args[1]) && is_numeric($args[1]) && strpos($args[1], ".") === false) {
                    $page = (int)$args[1];
                }
            }
        }

        $bans = [];

        foreach ($this->plugin->bans->getAll() as $ban) {
            if (is_array($ban) && isset($ban["name"])) {
                $type = isset($ban["expires"]) ? "Temporary" : "Permanent";
                $bans[] = [
                    "name"   => $ban["name"],
                    "type"   => $type,
                    "reason" => isset($ban["reason"]) ? $ban["reason"] : $this->plugin->getMessage("no-reason"),
                ];
            }
        }

        if ($search !== null) {
            $bans = array_filter($bans, function($ban) use ($search) {
                return strtolower(substr($ban["name"], 0, strlen($search))) === $search;
            });
            $bans = array_values($bans);
        }

        usort($bans, function($a, $b) {
            return strcasecmp($a["name"], $b["name"]);
        });

        $perPage = 10;
        $total = count($bans);
        $maxPage = max(1, (int)ceil($total / $perPage));
        if ($page < 1) $page = 1;
        if ($page > $maxPage) $page = $maxPage;

        $start = ($page - 1) * $perPage;
        $bans = array_slice($bans, $start, $perPage);

        $header = $this->plugin->getMessage("banlist-header");
        $header = str_replace(
            ["{page}", "{max}"],
            [$page, $maxPage],
            $header
        );
        $sender->sendMessage($header);

        if (empty($bans)) {
            if ($search !== null) {
                $msg = str_replace("{search}", $search, $this->plugin->getMessage("banlist-empty-filter"));
            } else {
                $msg = $this->plugin->getMessage("banlist-empty");
            }
            $sender->sendMessage($msg);
            return true;
        }

        $i = $start + 1;
        foreach ($bans as $ban) {
            $line = $this->plugin->getMessage("banlist-entry");
            $line = str_replace(
                ["{index}", "{player}", "{type}", "{reason}"],
                [$i, $ban["name"], $ban["type"], $ban["reason"]],
                $line
            );
            $sender->sendMessage($line);
            $i++;
        }

        if ($page < $maxPage) {
            $footer = $this->plugin->getMessage("banlist-next");
            $footer = str_replace("{next}", $page + 1, $footer);
            $sender->sendMessage($footer);
        }

        return true;
    }
}
