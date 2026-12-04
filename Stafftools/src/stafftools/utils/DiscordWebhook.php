<?php

namespace stafftools\utils;

/**
 * Sends Discord webhook embeds via cURL (PHP 5.6, PM2).
 * All calls are fire-and-forget (no response handling).
 */
class DiscordWebhook {

    /**
     * Send an embed to a webhook URL.
     *
     * @param string $url     Webhook URL
     * @param string $title   Embed title
     * @param string $desc    Embed description
     * @param int    $color   Decimal color (e.g. 0xFF0000 for red)
     * @param array  $fields  [ ["name" => ..., "value" => ..., "inline" => bool], ... ]
     * @param string $footer  Footer text (optional)
     */
    public static function send($url, $title, $desc, $color, array $fields = [], $footer = "") {
        if (empty($url)) return;

        $embed = [
            "title"       => $title,
            "description" => $desc,
            "color"       => $color,
            "fields"      => $fields,
        ];

        if ($footer !== "") {
            $embed["footer"] = ["text" => $footer];
        }

        $embed["timestamp"] = date("c"); // ISO 8601

        $payload = json_encode(["embeds" => [$embed]]);

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST,           true);
        curl_setopt($ch, CURLOPT_POSTFIELDS,     $payload);
        curl_setopt($ch, CURLOPT_HTTPHEADER,     ["Content-Type: application/json"]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT,        5);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_exec($ch);
        curl_close($ch);
    }
}
