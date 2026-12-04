<?php

namespace stafftools;

use pocketmine\plugin\PluginBase;
use pocketmine\utils\Config;
use stafftools\commands\StaffToolsCommand;
use stafftools\commands\BanCommand;
use stafftools\commands\UnbanCommand;
use stafftools\commands\MuteCommand;
use stafftools\commands\UnmuteCommand;
use stafftools\commands\KickCommand;
use stafftools\commands\CheckCommand;
use stafftools\commands\ExceptionCommand;
use stafftools\commands\BlockCommand;
use stafftools\commands\UnblockCommand;
use stafftools\commands\FreezeCommand;
use stafftools\commands\UnfreezeCommand;
use stafftools\commands\ClearChatCommand;
use stafftools\commands\SpectateCommand;
use stafftools\commands\BanlistCommand;
use stafftools\commands\MutelistCommand;
use stafftools\commands\AliasCommand;
use stafftools\commands\QueueCommand;
use stafftools\listeners\PunishListener;
use stafftools\utils\DiscordWebhook;

class Main extends PluginBase {

    public $bans;
    public $mutes;
    public $blocks;
    public $exceptions;
    public $messages;
    public $aliases;
    public $webhooks;
    public $frozen = [];

    public function onEnable() {
        @mkdir($this->getDataFolder());

        $this->bans       = new Config($this->getDataFolder() . "bans.yml",       Config::YAML);
        $this->mutes      = new Config($this->getDataFolder() . "mutes.yml",      Config::YAML);
        $this->blocks     = new Config($this->getDataFolder() . "blocks.yml",     Config::YAML);
        $this->exceptions = new Config($this->getDataFolder() . "exceptions.yml", Config::YAML);
        $this->messages   = new Config($this->getDataFolder() . "messages.yml",   Config::YAML);
        $this->aliases    = new Config($this->getDataFolder() . "aliases.yml",    Config::YAML);
        $this->webhooks   = new Config($this->getDataFolder() . "webhooks.yml",   Config::YAML);

        $this->getServer()->getPluginManager()->registerEvents(new PunishListener($this), $this);

        $this->registerCommand(new StaffToolsCommand($this), "stafftools");
        $this->registerCommand(new BanCommand($this),        "ban");
        $this->registerCommand(new UnbanCommand($this),      "unban");
        $this->registerCommand(new MuteCommand($this),       "mute");
        $this->registerCommand(new UnmuteCommand($this),     "unmute");
        $this->registerCommand(new KickCommand($this),       "kick");
        $this->registerCommand(new CheckCommand($this),      "check");
        $this->registerCommand(new ExceptionCommand($this),  "exception");
        $this->registerCommand(new BlockCommand($this),      "block");
        $this->registerCommand(new UnblockCommand($this),    "unblock");
        $this->registerCommand(new FreezeCommand($this),     "freeze");
        $this->registerCommand(new UnfreezeCommand($this),   "unfreeze");
        $this->registerCommand(new ClearChatCommand($this),  "clearchat");
        $this->registerCommand(new SpectateCommand($this),   "spectate");
        $this->registerCommand(new BanlistCommand($this),    "banlist");
        $this->registerCommand(new MutelistCommand($this),   "mutelist");
        $this->registerCommand(new AliasCommand($this),      "alias");

        // Queue punishments — same class, one instance per action.
        // Auto-detects whether the target is a player name, IP, or CID.
        $this->registerCommand(new QueueCommand($this, "ban"),   "qban");
        $this->registerCommand(new QueueCommand($this, "mute"),  "qmute");
        $this->registerCommand(new QueueCommand($this, "block"), "qblock");
    }

    private function registerCommand($command, $name) {
        $aliasList      = $this->aliases->get($name, []);
        $currentAliases = $command->getAliases();
        $command->setAliases(array_merge($currentAliases, $aliasList));
        $this->getServer()->getCommandMap()->register("stafftools", $command);
    }

    /**
     * Fire a Discord webhook for a punishment type.
     *
     * @param string $type    Key matching webhooks.yml (e.g. "ban", "tempban")
     * @param array  $replace Placeholder map e.g. ["player" => "Steve", "reason" => "hacking"]
     */
    public function sendWebhook($type, array $replace = []) {
        $url = $this->webhooks->getNested("webhooks." . $type, "");
        if (empty($url)) return;

        $color  = (int) $this->webhooks->getNested("colors." . $type, 15158332);
        $footer = (string) $this->webhooks->get("footer", "");

        $fmt   = $this->webhooks->getNested("formats." . $type, []);
        $title = $this->formatWebhookString(isset($fmt["title"]) ? $fmt["title"] : $type, $replace);
        $desc  = $this->formatWebhookString(isset($fmt["desc"])  ? $fmt["desc"]  : "",   $replace);

        $fields = [];
        $rawFields = isset($fmt["fields"]) && is_array($fmt["fields"]) ? $fmt["fields"] : [];
        foreach ($rawFields as $f) {
            if (!isset($f["label"]) || !isset($f["value"])) continue;
            $fields[] = [
                "name"   => $this->formatWebhookString($f["label"], $replace),
                "value"  => $this->formatWebhookString($f["value"], $replace),
                "inline" => isset($f["inline"]) ? (bool) $f["inline"] : false,
            ];
        }

        DiscordWebhook::send($url, $title, $desc, $color, $fields, $footer);
    }

    private function formatWebhookString($str, array $replace) {
        foreach ($replace as $k => $v) {
            $str = str_replace("{" . $k . "}", $v, $str);
        }
        return $str;
    }

    public function getMessage($key, $replace = []) {
        $msg = $this->messages->get($key, $key);
        foreach ($replace as $k => $v) {
            $msg = str_replace("{" . $k . "}", $v, $msg);
        }
        return $msg;
    }
}
