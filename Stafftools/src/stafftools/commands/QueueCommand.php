<?php

namespace stafftools\commands;

use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\Player;
use stafftools\Main;
use stafftools\utils\TimeUtils;

/**
 * Unified "queue" punishment command.
 *
 * One instance of this class is registered per action ("ban", "mute", "block"),
 * producing /qban, /qmute and /qblock — all sharing this exact same logic.
 *
 * The target can be a player name, an IP, or a Client ID (CID) and the type
 * is auto-detected ("/qtype"):
 *   - 123.45.67.89          -> IP        (dotted IPv4 pattern)
 *   - 191991992299292919    -> CID       (purely numeric)
 *   - Notch                 -> Player name (anything else)
 *
 * Works whether the target is online or not. If they ARE online, the
 * punishment is also enforced immediately (kicked for bans, notified for
 * mutes/blocks). If they are offline, the entry sits in the same bans/
 * mutes/blocks storage the rest of the plugin already uses, and is
 * enforced automatically the next time they connect or act (this is
 * already handled by PunishListener, which matches on name/cid/ip).
 *
 * Usage:
 *   /q<action> <player|ip|cid> [reason] [time]
 *   /q<action> list [search] [page]
 *
 * A reason is never required — omit it and "No reason provided." is used.
 */
class QueueCommand extends Command {

    use TimeUtils;

    /** @var Main */
    private $plugin;

    /** @var string ban|mute|block */
    private $action;

    public function __construct(Main $plugin, $action) {
        $this->action = $action;
        parent::__construct(
            "q" . $action,
            "Queue a " . $action . " by player name, IP, or CID",
            "/q" . $action . " <player|ip|cid> [reason] [time]"
        );
        $this->setPermission("stafftools.command.q" . $action);
        $this->plugin = $plugin;
    }

    public function execute(CommandSender $sender, $label, array $args) {
        if (!$this->testPermission($sender)) return true;

        if (count($args) < 1) {
            $sender->sendMessage($this->plugin->getMessage("queue-usage", ["action" => $this->action]));
            return true;
        }

        if (strtolower($args[0]) === "list") {
            $this->handleList($sender, array_slice($args, 1));
            return true;
        }

        $this->handlePunish($sender, $args);
        return true;
    }

    // ── Punish ────────────────────────────────────────────────────────────

    private function handlePunish(CommandSender $sender, array $args) {
        $rawTarget = array_shift($args);
        $type      = $this->detectType($rawTarget);
        $config    = $this->getConfigFor();
        $punisher  = $sender instanceof Player ? $sender->getName() : "Console";

        // Exceptions only make sense for name-based targets.
        if ($type === "name") {
            $exceptions = array_map("strtolower", $this->plugin->exceptions->get("exceptions", []));
            if (in_array(strtolower($rawTarget), $exceptions)) {
                $sender->sendMessage($this->plugin->getMessage("exception-msg", ["player" => $rawTarget]));
                return;
            }
        }

        $key = $type === "name" ? strtolower($rawTarget) : $rawTarget;

        if ($this->findExisting($config, $type, $key) !== null) {
            $sender->sendMessage($this->plugin->getMessage("queue-already", [
                "target" => $rawTarget,
                "action" => $this->action,
            ]));
            return;
        }

        // Last argument may be a duration (e.g. 1d, 2h30m) — always optional.
        $lastArg  = end($args);
        $duration = ($lastArg !== false && preg_match('/^\d+[dhms]/', $lastArg))
            ? $this->parseDuration($lastArg) : 0;
        if ($duration > 0) array_pop($args);

        // Reason is always optional.
        $reason = count($args) > 0 ? implode(" ", $args) : $this->plugin->getMessage("no-reason");
        $date   = date("Y-m-d H:i:s");

        $entry = [
            "punisher" => $punisher,
            "date"     => $date,
            "reason"   => $reason,
            "name"     => $type === "name" ? $rawTarget : "",
            "ip"       => $type === "ip"   ? $rawTarget : "",
            "cid"      => $type === "cid"  ? (int) $rawTarget : 0,
        ];

        // If the target happens to be online right now, enrich the entry
        // with their real identifiers and enforce the punishment on the spot.
        $online = $this->findOnline($type, $rawTarget);
        if ($online instanceof Player) {
            $entry["name"] = $online->getName();
            $entry["cid"]  = $online->getClientId();
            $entry["ip"]   = $online->getAddress();
        }

        if ($duration > 0) $entry["expires"] = time() + $duration;

        $config->set($key, $entry);
        $config->save();

        $replace = [
            "target" => $rawTarget,
            "type"   => strtoupper($type),
            "action" => $this->action,
            "reason" => $reason,
        ];

        if ($duration > 0) {
            $replace["time"] = $this->formatDuration($duration);
            $sender->sendMessage($this->plugin->getMessage("queue-added-temp", $replace));
        } else {
            $sender->sendMessage($this->plugin->getMessage("queue-added", $replace));
        }

        $this->plugin->getServer()->broadcastMessage(
            $this->plugin->getMessage("queue-broadcast", [
                "target"   => $rawTarget,
                "type"     => strtoupper($type),
                "action"   => $this->action,
                "punisher" => $punisher,
                "reason"   => $reason,
            ])
        );

        $webhookData = [
            "player"   => $entry["name"] !== "" ? $entry["name"] : $rawTarget,
            "punisher" => $punisher,
            "reason"   => $reason,
            "date"     => $date,
        ];
        if ($duration > 0) $webhookData["time"] = $this->formatDuration($duration);
        $this->plugin->sendWebhook("q" . $this->action, $webhookData);

        if ($online instanceof Player) {
            $this->enforce($sender, $online, $punisher, $reason, $duration > 0 ? $this->formatDuration($duration) : null);
        }
    }

    private function enforce(CommandSender $sender, Player $target, $punisher, $reason, $formattedTime) {
        $replace = ["reason" => $reason, "punisher" => $punisher];
        if ($formattedTime !== null) $replace["time"] = $formattedTime;

        switch ($this->action) {
            case "ban":
                $key = $formattedTime !== null ? "tempban-msg" : "ban-msg";
                $target->kick($this->plugin->getMessage($key, $replace), false);
                break;
            case "mute":
                $key = $formattedTime !== null ? "tempmute-msg" : "muted-msg";
                $target->sendMessage($this->plugin->getMessage($key, $replace));
                break;
            case "block":
                $key = $formattedTime !== null ? "block-msg-temp" : "block-msg";
                $target->sendMessage($this->plugin->getMessage($key, $replace));
                break;
        }

        $sender->sendMessage($this->plugin->getMessage("queue-enforced", [
            "target" => $target->getName(),
            "action" => $this->action,
        ]));
    }

    // ── List ──────────────────────────────────────────────────────────────

    private function handleList(CommandSender $sender, array $args) {
        $config = $this->getConfigFor();

        $search = null;
        $page   = 1;

        if (isset($args[0])) {
            if (is_numeric($args[0]) && strpos($args[0], ".") === false) {
                $page = (int) $args[0];
            } else {
                $search = strtolower($args[0]);
                if (isset($args[1]) && is_numeric($args[1]) && strpos($args[1], ".") === false) {
                    $page = (int) $args[1];
                }
            }
        }

        $entries = [];
        foreach ($config->getAll() as $key => $data) {
            if (!is_array($data)) continue;

            $target = "";
            if (!empty($data["name"])) $target = $data["name"];
            elseif (!empty($data["ip"])) $target = $data["ip"];
            elseif (!empty($data["cid"])) $target = (string) $data["cid"];
            else $target = (string) $key;

            $entries[] = [
                "target" => $target,
                "type"   => isset($data["expires"]) ? "Temporary" : "Permanent",
                "reason" => isset($data["reason"]) ? $data["reason"] : $this->plugin->getMessage("no-reason"),
            ];
        }

        if ($search !== null) {
            $entries = array_values(array_filter($entries, function ($e) use ($search) {
                return strtolower(substr($e["target"], 0, strlen($search))) === $search;
            }));
        }

        usort($entries, function ($a, $b) { return strcasecmp($a["target"], $b["target"]); });

        $perPage = 10;
        $total   = count($entries);
        $maxPage = max(1, (int) ceil($total / $perPage));
        if ($page < 1) $page = 1;
        if ($page > $maxPage) $page = $maxPage;

        $start = ($page - 1) * $perPage;
        $slice = array_slice($entries, $start, $perPage);

        $sender->sendMessage($this->plugin->getMessage("queue-list-header", [
            "action" => ucfirst($this->action),
            "page"   => $page,
            "max"    => $maxPage,
        ]));

        if (empty($slice)) {
            $sender->sendMessage($search !== null
                ? $this->plugin->getMessage("queue-list-empty-filter", ["search" => $search])
                : $this->plugin->getMessage("queue-list-empty", ["action" => $this->action]));
            return;
        }

        $i = $start + 1;
        foreach ($slice as $entry) {
            $sender->sendMessage($this->plugin->getMessage("queue-list-entry", [
                "index"  => $i,
                "target" => $entry["target"],
                "type"   => $entry["type"],
                "reason" => $entry["reason"],
            ]));
            $i++;
        }

        if ($page < $maxPage) {
            $sender->sendMessage($this->plugin->getMessage("queue-list-next", [
                "action" => $this->action,
                "next"   => $page + 1,
            ]));
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────

    private function getConfigFor() {
        switch ($this->action) {
            case "ban":   return $this->plugin->bans;
            case "mute":  return $this->plugin->mutes;
            case "block": return $this->plugin->blocks;
        }
        return $this->plugin->bans;
    }

    /**
     * /qtype detection: nick, ip, or cid.
     */
    private function detectType($value) {
        if (preg_match('/^(\d{1,3}\.){3}\d{1,3}$/', $value)) return "ip";
        if (preg_match('/^\d+$/', $value)) return "cid";
        return "name";
    }

    private function findExisting($config, $type, $key) {
        if ($config->exists($key)) return $key;

        foreach ($config->getAll() as $entryKey => $data) {
            if (!is_array($data)) continue;
            if ($type === "name" && strtolower($data["name"] ?? "") === strtolower($key)) return $entryKey;
            if ($type === "ip"   && ($data["ip"] ?? "") === $key) return $entryKey;
            if ($type === "cid"  && (string) ($data["cid"] ?? "") === (string) $key) return $entryKey;
        }
        return null;
    }

    private function findOnline($type, $value) {
        foreach ($this->plugin->getServer()->getOnlinePlayers() as $player) {
            switch ($type) {
                case "name":
                    if (strpos(strtolower($player->getName()), strtolower($value)) === 0) return $player;
                    break;
                case "ip":
                    if ($player->getAddress() === $value) return $player;
                    break;
                case "cid":
                    if ((string) $player->getClientId() === (string) $value) return $player;
                    break;
            }
        }
        return null;
    }
}
