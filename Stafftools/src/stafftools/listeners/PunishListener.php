<?php

namespace stafftools\listeners;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerPreLoginEvent;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerKickEvent;
use pocketmine\event\player\PlayerCommandPreprocessEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\Player;
use stafftools\Main;
use stafftools\utils\TimeUtils;

class PunishListener implements Listener {

    use TimeUtils;

    private $plugin;

    public function __construct(Main $plugin) {
        $this->plugin = $plugin;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function isException(Player $player) {
        $exceptions = $this->plugin->exceptions->get("exceptions", []);
        return in_array(strtolower($player->getName()), array_map("strtolower", $exceptions));
    }

    // ── Events ────────────────────────────────────────────────────────────────

    /**
     * Block frozen players from moving.
     * frozen[$name] = ["expires" => timestamp|null, "reason" => string]
     * If expires is null it is permanent; if expired, auto-unfreeze.
     */
    public function onMove(PlayerMoveEvent $event) {
        $player = $event->getPlayer();
        if ($this->isException($player)) return;

        $name = strtolower($player->getName());
        if (!isset($this->plugin->frozen[$name])) return;

        $freeze = $this->plugin->frozen[$name];

        // Handle temp freeze expiry
        if (isset($freeze["expires"]) && $freeze["expires"] !== null) {
            if (time() >= $freeze["expires"]) {
                unset($this->plugin->frozen[$name]);
                $player->sendMessage($this->plugin->getMessage("unfreeze-target"));
                return;
            }
        }

        // Still frozen — cancel movement
        if ($event->getFrom()->distanceSquared($event->getTo()) > 0) {
            $event->setTo($event->getFrom());
            $player->sendPopup($this->plugin->getMessage("freeze-popup"));
        }
    }

    /**
     * Check bans on login.
     * An entry with "expires" key is a temp ban; without it is permanent.
     */
    public function onPreLogin(PlayerPreLoginEvent $event) {
        $player = $event->getPlayer();
        if ($this->isException($player)) return;

        $playerName = strtolower($player->getName());
        $playerCid  = (int) $player->getClientId();
        $playerIp   = $player->getAddress();

        foreach ($this->plugin->bans->getAll() as $key => $ban) {
            if (!is_array($ban)) continue;

            $banName = strtolower($ban["name"] ?? "");
            $banCid  = isset($ban["cid"]) ? (int) $ban["cid"] : 0;
            $banIp   = $ban["ip"] ?? "";

            if ($banName !== $playerName && $banCid !== $playerCid && $banIp !== $playerIp) {
                continue;
            }

            // Temp ban
            if (isset($ban["expires"])) {
                $remaining = (int) $ban["expires"] - time();
                if ($remaining > 0) {
                    $event->setKickMessage($this->plugin->getMessage("tempban-msg", [
                        "reason"   => $ban["reason"],
                        "punisher" => $ban["punisher"],
                        "time"     => $this->formatDuration($remaining),
                    ]));
                    $event->setCancelled(true);
                } else {
                    $this->plugin->bans->remove($key);
                    $this->plugin->bans->save();
                }
                return;
            }

            // Permanent ban
            $event->setKickMessage($this->plugin->getMessage("ban-msg", [
                "reason"   => $ban["reason"],
                "punisher" => $ban["punisher"],
            ]));
            $event->setCancelled(true);
            return;
        }
    }

    /**
     * Prevent blocked players from running commands.
     * An entry with "expires" key is a temp block; without it is permanent.
     */
    public function onCommand(PlayerCommandPreprocessEvent $event) {
        $player = $event->getPlayer();
        if ($this->isException($player)) return;

        if (strpos($event->getMessage(), "/") !== 0) return;

        $name = strtolower($player->getName());
        if (!$this->plugin->blocks->exists($name)) return;

        $block = $this->plugin->blocks->get($name);
        if (!is_array($block)) return;

        // Temp block
        if (isset($block["expires"])) {
            $remaining = (int) $block["expires"] - time();
            if ($remaining > 0) {
                $event->setCancelled(true);
                $player->sendMessage($this->plugin->getMessage("block-msg-temp", [
                    "punisher" => $block["punisher"],
                    "reason"   => $block["reason"],
                    "time"     => $this->formatDuration($remaining),
                ]));
            } else {
                $this->plugin->blocks->remove($name);
                $this->plugin->blocks->save();
            }
            return;
        }

        // Permanent block
        $event->setCancelled(true);
        $player->sendMessage($this->plugin->getMessage("block-msg", [
            "punisher" => $block["punisher"],
            "reason"   => $block["reason"],
        ]));
    }

    /**
     * Block muted players from chatting.
     * An entry with "expires" key is a temp mute; without it is permanent.
     */
    public function onChat(PlayerChatEvent $event) {
        $player = $event->getPlayer();
        if ($this->isException($player)) return;

        $name = strtolower($player->getName());
        if (!$this->plugin->mutes->exists($name)) return;

        $mute = $this->plugin->mutes->get($name);
        if (!is_array($mute)) return;

        // Temp mute
        if (isset($mute["expires"])) {
            $remaining = (int) $mute["expires"] - time();
            if ($remaining > 0) {
                $event->setCancelled(true);
                $player->sendMessage($this->plugin->getMessage("tempmute-msg", [
                    "reason"   => $mute["reason"],
                    "punisher" => $mute["punisher"],
                    "time"     => $this->formatDuration($remaining),
                ]));
            } else {
                $this->plugin->mutes->remove($name);
                $this->plugin->mutes->save();
            }
            return;
        }

        // Permanent mute
        $event->setCancelled(true);
        $player->sendMessage($this->plugin->getMessage("mute-msg"));
    }

    /**
     * Cancel kicks for exception players.
     */
    public function onKick(PlayerKickEvent $event) {
        if ($this->isException($event->getPlayer())) {
            $event->setCancelled(true);
        }
    }
}
