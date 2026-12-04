<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class MutelistCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("mutelist", "View list of muted players", "/mutelist [page|search] [page]");
        $this->setPermission("stafftools.command.mutelist");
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

        $mutes = [];

        foreach ($this->plugin->mutes->getAll() as $name => $mute) {
            if (is_array($mute) && isset($mute["name"])) {
                $type = isset($mute["expires"]) ? "Temporary" : "Permanent";
                $mutes[] = [
                    "name" => $mute["name"],
                    "type" => $type,
                ];
            }
        }

        if ($search !== null) {
            $mutes = array_filter($mutes, function($mute) use ($search) {
                return strtolower(substr($mute["name"], 0, strlen($search))) === $search;
            });
            $mutes = array_values($mutes);
        }

        usort($mutes, function($a, $b) {
            return strcasecmp($a["name"], $b["name"]);
        });

        $perPage = 10;
        $total = count($mutes);
        $maxPage = max(1, (int)ceil($total / $perPage));
        if ($page < 1) $page = 1;
        if ($page > $maxPage) $page = $maxPage;

        $start = ($page - 1) * $perPage;
        $mutes = array_slice($mutes, $start, $perPage);

        $header = $this->plugin->getMessage("mutelist-header");
        $header = str_replace(
            ["{page}", "{max}"],
            [$page, $maxPage],
            $header
        );
        $sender->sendMessage($header);

        if (empty($mutes)) {
            if ($search !== null) {
                $msg = str_replace("{search}", $search, $this->plugin->getMessage("mutelist-empty-filter"));
            } else {
                $msg = $this->plugin->getMessage("mutelist-empty");
            }
            $sender->sendMessage($msg);
            return true;
        }

        $i = $start + 1;
        foreach ($mutes as $mute) {
            $line = $this->plugin->getMessage("mutelist-entry");
            $line = str_replace(
                ["{index}", "{player}", "{type}"],
                [$i, $mute["name"], $mute["type"]],
                $line
            );
            $sender->sendMessage($line);
            $i++;
        }

        if ($page < $maxPage) {
            $footer = $this->plugin->getMessage("mutelist-next");
            $footer = str_replace("{next}", $page + 1, $footer);
            $sender->sendMessage($footer);
        }

        return true;
    }
}
