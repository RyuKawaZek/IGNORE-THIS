<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\Player;
use stafftools\Main;

class SpectateCommand extends Command implements Listener {

    private $plugin;
    /** @var string[] senderName => targetName */
    private static $spectating = [];

    public function __construct(Main $plugin) {
        parent::__construct("spectate", "Spectate a player", "/spectate <player|stop>");
        $this->setPermission("stafftools.command.spectate");
        $this->plugin = $plugin;

        $plugin->getServer()->getPluginManager()->registerEvents($this, $plugin);
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (!$sender instanceof Player) {
            $sender->sendMessage($this->plugin->getMessage("in-game-only"));
            return true;
        }

        // Already spectating -> ignore duplicate no-op toggle, just re-teleport if a new target was given
        $alreadySpectating = isset(self::$spectating[$sender->getName()]);

        if (count($args) < 1) {
            if ($alreadySpectating) {
                // already spectating, /spectate with no args again -> no-op, don't re-run setup
                $sender->sendMessage($this->plugin->getMessage("spectate-enabled"));
                return true;
            }
            // /spectate with no target -> plain spectator mode, no teleport
            $this->startSpectating($sender, null);
            return true;
        }

        $action = strtolower($args[0]);

        if ($action === "stop") {
            $this->stopSpectating($sender);
            return true;
        }

        if ($alreadySpectating) {
            $this->stopSpectating($sender, false);
        }

        $target = null;
        $search = strtolower($args[0]);
        foreach ($this->plugin->getServer()->getOnlinePlayers() as $p) {
            if (strpos(strtolower($p->getName()), $search) === 0) {
                $target = $p;
                break;
            }
        }

        if (!$target instanceof Player) {
            $sender->sendMessage(str_replace("{player}", $args[0], $this->plugin->getMessage("not-found")));
            return true;
        }

        if ($target === $sender) {
            $sender->sendMessage($this->plugin->getMessage("spectate-self"));
            return true;
        }

        $this->startSpectating($sender, $target);

        return true;
    }

    public static function isSpectating(Player $player) {
        return isset(self::$spectating[$player->getName()]);
    }

    private function startSpectating(Player $sender, Player $target = null) {
        $sender->setGamemode(Player::SURVIVAL);
        $sender->setAllowFlight(true);

        // teleport to target, if one was given
        if ($target !== null) {
            $sender->teleport($target);
        }

        // hide sender from everyone except other spectators; show sender everyone else who's spectating
        foreach ($this->plugin->getServer()->getOnlinePlayers() as $p) {
            if ($p === $sender) {
                continue;
            }

            if (isset(self::$spectating[$p->getName()])) {
                // other spectators can see each other
                $p->showPlayer($sender);
                $sender->showPlayer($p);
            } else {
                $p->hidePlayer($sender);
            }
        }

        // use a placeholder so isset() checks still register sender as spectating
        self::$spectating[$sender->getName()] = $target !== null ? $target->getName() : "";

        if ($target !== null) {
            $sender->sendMessage(str_replace("{player}", $target->getName(), $this->plugin->getMessage("spectate-flight")));
        } else {
            $sender->sendMessage($this->plugin->getMessage("spectate-enabled"));
        }
    }

    private function stopSpectating(Player $sender, $notify = true) {
        $wasTracked = isset(self::$spectating[$sender->getName()]);

        if (!$wasTracked && $notify) {
            $sender->sendMessage($this->plugin->getMessage("spectate-not-spectating"));
        }

        // always force a full reset, even if the map was desynced, so the player
        // can never get stuck hidden/flying with no way to recover
        unset(self::$spectating[$sender->getName()]);

        $sender->setGamemode(Player::SURVIVAL);
        $sender->setAllowFlight(false);

        foreach ($this->plugin->getServer()->getOnlinePlayers() as $p) {
            if ($p !== $sender) {
                $p->showPlayer($sender);
                $sender->showPlayer($p);
            }
        }

        if ($wasTracked && $notify) {
            $sender->sendMessage($this->plugin->getMessage("spectate-stop"));
        }
    }

    // ---- Listener: block place/break/hit while spectating ----

    public function onBlockBreak(BlockBreakEvent $event) {
        $player = $event->getPlayer();
        if ($player instanceof Player && self::isSpectating($player)) {
            $event->setCancelled(true);
        }
    }

    public function onBlockPlace(BlockPlaceEvent $event) {
        $player = $event->getPlayer();
        if ($player instanceof Player && self::isSpectating($player)) {
            $event->setCancelled(true);
        }
    }

    public function onEntityDamage(EntityDamageEvent $event) {
        // the spectator's target, if the spectator was hit
        $entity = $event->getEntity();
        if ($entity instanceof Player && self::isSpectating($entity)) {
            $event->setCancelled(true);
            return;
        }

        // if this is an entity-vs-entity hit, also block the spectator from dealing damage
        if ($event instanceof \pocketmine\event\entity\EntityDamageByEntityEvent) {
            $damager = $event->getDamager();
            if ($damager instanceof Player && self::isSpectating($damager)) {
                $event->setCancelled(true);
            }
        }
    }
}
