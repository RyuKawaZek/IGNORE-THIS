<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use stafftools\Main;

class CheckCommand extends Command {

    private $plugin;

    public function __construct(Main $plugin) {
        parent::__construct("check", "Check punishments of a player", "/check <player>");
        $this->setPermission("stafftools.command.check");
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (empty($args)) {
            $sender->sendMessage($this->plugin->getMessage("check-usage"));
            return true;
        }

        $targetName = strtolower(array_shift($args));

        if (
            !$this->plugin->bans->exists($targetName) &&
            !$this->plugin->mutes->exists($targetName) &&
            !$this->plugin->blocks->exists($targetName)
        ) {
            $sender->sendMessage($this->plugin->getMessage("check-no-record", ["player" => ucfirst($targetName)]));
            return true;
        }

        $msg = ">> " . $this->plugin->getMessage("check-header", ["player" => ucfirst($targetName)]) . "\n";
        $msg .= $this->plugin->getMessage("check-line-separator") . "\n";

        // Ban check — supports both permanent and temp bans (stored in same file, "expires" key = temp)
        if ($this->plugin->bans->exists($targetName)) {
            $ban = $this->plugin->bans->get($targetName);
            if (isset($ban["expires"])) {
                $remaining = $ban["expires"] - time();
                if ($remaining > 0) {
                    $msg .= $this->plugin->getMessage("check-banned-temporary") . "\n";
                    $msg .= $this->plugin->getMessage("check-date", ["date" => isset($ban["date"]) ? $ban["date"] : "Unknown"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-reason", ["reason" => isset($ban["reason"]) ? $ban["reason"] : "None"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-by", ["staff" => isset($ban["punisher"]) ? $ban["punisher"] : "Console"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-remaining", ["time" => $this->formatTime($remaining)]) . "\n";
                } else {
                    $msg .= $this->plugin->getMessage("check-banned-expired") . "\n";
                }
            } else {
                $msg .= $this->plugin->getMessage("check-banned-permanent") . "\n";
                $msg .= $this->plugin->getMessage("check-date", ["date" => isset($ban["date"]) ? $ban["date"] : "Unknown"]) . "\n";
                $msg .= $this->plugin->getMessage("check-reason", ["reason" => isset($ban["reason"]) ? $ban["reason"] : "None"]) . "\n";
                $msg .= $this->plugin->getMessage("check-by", ["staff" => isset($ban["punisher"]) ? $ban["punisher"] : "Console"]) . "\n";
            }
        } else {
            $msg .= $this->plugin->getMessage("check-banned-no") . "\n";
        }

        // Mute check
        if ($this->plugin->mutes->exists($targetName)) {
            $mute = $this->plugin->mutes->get($targetName);
            if (isset($mute["expires"])) {
                $remaining = $mute["expires"] - time();
                if ($remaining > 0) {
                    $msg .= $this->plugin->getMessage("check-muted-temporary") . "\n";
                    $msg .= $this->plugin->getMessage("check-date", ["date" => isset($mute["date"]) ? $mute["date"] : "Unknown"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-reason", ["reason" => isset($mute["reason"]) ? $mute["reason"] : "None"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-by", ["staff" => isset($mute["punisher"]) ? $mute["punisher"] : "Console"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-remaining", ["time" => $this->formatTime($remaining)]) . "\n";
                } else {
                    $msg .= $this->plugin->getMessage("check-muted-expired") . "\n";
                }
            } else {
                $msg .= $this->plugin->getMessage("check-muted-permanent") . "\n";
                $msg .= $this->plugin->getMessage("check-date", ["date" => isset($mute["date"]) ? $mute["date"] : "Unknown"]) . "\n";
                $msg .= $this->plugin->getMessage("check-reason", ["reason" => isset($mute["reason"]) ? $mute["reason"] : "None"]) . "\n";
                $msg .= $this->plugin->getMessage("check-by", ["staff" => isset($mute["punisher"]) ? $mute["punisher"] : "Console"]) . "\n";
            }
        } else {
            $msg .= $this->plugin->getMessage("check-muted-no") . "\n";
        }

        // Block check
        if ($this->plugin->blocks->exists($targetName)) {
            $block = $this->plugin->blocks->get($targetName);
            if (isset($block["expires"])) {
                $remaining = $block["expires"] - time();
                if ($remaining > 0) {
                    $msg .= $this->plugin->getMessage("check-blocked-yes") . " (Temporary)\n";
                    $msg .= $this->plugin->getMessage("check-date", ["date" => isset($block["date"]) ? $block["date"] : "Unknown"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-reason", ["reason" => isset($block["reason"]) ? $block["reason"] : "None"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-by", ["staff" => isset($block["punisher"]) ? $block["punisher"] : "Console"]) . "\n";
                    $msg .= $this->plugin->getMessage("check-remaining", ["time" => $this->formatTime($remaining)]) . "\n";
                } else {
                    $msg .= $this->plugin->getMessage("check-blocked-yes") . " (Expired)\n";
                }
            } else {
                $msg .= $this->plugin->getMessage("check-blocked-yes") . "\n";
                $msg .= $this->plugin->getMessage("check-date", ["date" => isset($block["date"]) ? $block["date"] : "Unknown"]) . "\n";
                $msg .= $this->plugin->getMessage("check-reason", ["reason" => isset($block["reason"]) ? $block["reason"] : "None"]) . "\n";
                $msg .= $this->plugin->getMessage("check-by", ["staff" => isset($block["punisher"]) ? $block["punisher"] : "Console"]) . "\n";
            }
        } else {
            $msg .= $this->plugin->getMessage("check-blocked-no") . "\n";
        }

        $msg .= $this->plugin->getMessage("check-footer");
        $sender->sendMessage($msg);

        return true;
    }

    private function formatTime($seconds) {
        $d = (int)floor($seconds / 86400);
        $h = (int)floor(($seconds % 86400) / 3600);
        $m = (int)floor(($seconds % 3600) / 60);
        $s = $seconds % 60;
        return ($d > 0 ? $d . "d " : "") . ($h > 0 ? $h . "h " : "") . ($m > 0 ? $m . "m " : "") . ($s > 0 ? $s . "s" : "");
    }
}
