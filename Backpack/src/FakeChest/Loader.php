<?php

namespace FakeChest;

use FakeChest\Inventory\WindowInventory;
use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\utils\Config;
use pocketmine\Player;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\permission\Permission;
use pocketmine\inventory\Inventory;
use pocketmine\event\inventory\InventoryCloseEvent;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\event\entity\EntityTeleportEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\player\PlayerKickEvent;
use pocketmine\item\Item;
use pocketmine\item\enchantment\Enchantment;

class Loader extends PluginBase implements Listener {

    public $using = [];
    public $openInventories = [];
    public $cooldown = [];
    public $teleportLock = [];

    private $config;

    const PREFIX = "§l§b»§r§f ";

    public function onEnable(){

        @mkdir($this->getDataFolder(), 0755, true);
        @mkdir($this->getDataFolder() . "players/", 0755, true);

        $this->saveDefaultConfig();

        $this->config = new Config(
            $this->getDataFolder() . "config.yml",
            Config::YAML
        );

        $this->getServer()->getPluginManager()->registerEvents($this, $this);

        for($i = 1; $i <= 10; $i++){

            $perm = new Permission(
                "backpack.use." . $i,
                "Backpack slot " . $i,
                "op"
            );

            $this->getServer()->getPluginManager()->addPermission($perm);
        }

        $this->getLogger()->info("§aBackpack enabled");
    }

    public function saveDefaultConfig(){

        $file = $this->getDataFolder() . "config.yml";

        if(!file_exists($file)){

            $default = [

                "settings" => [
                    "command_cooldown" => 3,
                    "teleport_lock_duration" => 2,
                    "backpack_title" => "§6Backpack"
                ],

                "messages" => [
                    "teleport_locked" => "§cWait before opening backpack after teleporting",
                    "command_cooldown" => "§cSlow down",
                    "must_be_grounded" => "§cYou must be on ground",
                    "backpack_closed_teleport" => "§cBackpack closed due teleport",
                    "backpack_closed_air" => "§cCannot use backpack in air",
                    "no_permission" => "§cNo permission for backpack ",
                    "invalid_slot" => "§cUse /backpack <1-10>",
                    "closed_previous" => "§eClosed previous backpack",
                    "opened_backpack" => "§aOpened backpack"
                ]
            ];

            $cfg = new Config($file, Config::YAML, $default);
            $cfg->save();
        }
    }

    public function onJoin(PlayerJoinEvent $event){

        $player = $event->getPlayer();
        $name = strtolower($player->getName());

        $this->using[$name] = null;
        $this->openInventories[$name] = null;
        $this->cooldown[$name] = 0;
        $this->teleportLock[$name] = 0;

        // Always ensure player file + all vaults exist
        $this->createVault($player);
    }

    public function onQuit(PlayerQuitEvent $event){
        $this->forceSave($event->getPlayer());
    }

    public function onKick(PlayerKickEvent $event){
        $this->forceSave($event->getPlayer());
    }

    public function forceSave(Player $player){

        $name = strtolower($player->getName());

        if(
            isset($this->using[$name]) &&
            $this->using[$name] !== null &&
            isset($this->openInventories[$name]) &&
            $this->openInventories[$name] instanceof WindowInventory
        ){

            $this->saveInventoryData(
                $player,
                $this->openInventories[$name],
                $this->using[$name]
            );
        }

        unset($this->using[$name]);
        unset($this->openInventories[$name]);
        unset($this->cooldown[$name]);
        unset($this->teleportLock[$name]);
    }

    public function onTeleport(EntityTeleportEvent $event){

        $entity = $event->getEntity();

        if(!$entity instanceof Player){
            return;
        }

        $name = strtolower($entity->getName());

        if(
            isset($this->using[$name]) &&
            $this->using[$name] !== null
        ){

            if(
                isset($this->openInventories[$name]) &&
                $this->openInventories[$name] instanceof WindowInventory
            ){

                $this->saveInventoryData(
                    $entity,
                    $this->openInventories[$name],
                    $this->using[$name]
                );

                $entity->removeWindow($this->openInventories[$name]);
            }

            $this->using[$name] = null;
            $this->openInventories[$name] = null;

            $entity->sendMessage(
                self::PREFIX .
                $this->config->getNested("messages.backpack_closed_teleport")
            );
        }

        $lock = $this->config->getNested("settings.teleport_lock_duration");

        $this->teleportLock[$name] = microtime(true) + $lock;
    }

    public function onCommand(CommandSender $sender, Command $command, $label, array $args){

        if(!$sender instanceof Player){
            return true;
        }

        if(strtolower($command->getName()) !== "backpack"){
            return true;
        }

        $name = strtolower($sender->getName());

        if(
            isset($this->teleportLock[$name]) &&
            microtime(true) < $this->teleportLock[$name]
        ){

            $sender->sendMessage(
                self::PREFIX .
                $this->config->getNested("messages.teleport_locked")
            );

            return true;
        }

        $cooldown = $this->config->getNested("settings.command_cooldown");

        if(
            isset($this->cooldown[$name]) &&
            microtime(true) - $this->cooldown[$name] < $cooldown
        ){

            $sender->sendMessage(
                self::PREFIX .
                $this->config->getNested("messages.command_cooldown")
            );

            return true;
        }

        $this->cooldown[$name] = microtime(true);

        if(!$sender->isOnGround()){

            $sender->sendMessage(
                self::PREFIX .
                $this->config->getNested("messages.must_be_grounded")
            );

            return true;
        }

        if(
            isset($this->openInventories[$name]) &&
            $this->openInventories[$name] instanceof WindowInventory
        ){

            $sender->removeWindow($this->openInventories[$name]);

            $this->using[$name] = null;
            $this->openInventories[$name] = null;
        }

        $slot = 1;

        if(isset($args[0])){

            $slot = (int)$args[0];

            if($slot < 1 || $slot > 10){

                $sender->sendMessage(
                    self::PREFIX .
                    $this->config->getNested("messages.invalid_slot")
                );

                return true;
            }
        }

        if(!$sender->hasPermission("backpack.use." . $slot)){

            $sender->sendMessage(
                self::PREFIX .
                $this->config->getNested("messages.no_permission") .
                $slot
            );

            return true;
        }

        $inventory = $this->loadVault($sender, $slot);

        $sender->addWindow($inventory);

        $this->using[$name] = $slot;
        $this->openInventories[$name] = $inventory;

        return true;
    }

    public function hasPrivateVault($player){

        if($player instanceof Player){
            $player = $player->getName();
        }

        return file_exists(
            $this->getDataFolder() .
            "players/" .
            strtolower($player) .
            ".yml"
        );
    }

    public function createVault($player, $number = null){

        if($player instanceof Player){
            $player = $player->getName();
        }

        $player = strtolower($player);

        $file = $this->getDataFolder() . "players/" . $player . ".yml";

        $cfg = new Config($file, Config::YAML);

        for($vault = 1; $vault <= 10; $vault++){

            if($cfg->exists($vault)){
                continue;
            }

            for($slot = 0; $slot <= 26; $slot++){

                $cfg->setNested(
                    $vault . ".items." . $slot,
                    null
                );
            }
        }

        $cfg->save();
    }

    public function loadVault(Player $player, $number){

        $title = $this->config->getNested("settings.backpack_title");

        $inventory = new WindowInventory(
            $player,
            27,
            $title . " #" . $number
        );

        $cfg = new Config(
            $this->getDataFolder() .
            "players/" .
            strtolower($player->getName()) .
            ".yml",
            Config::YAML
        );

        for($i = 0; $i <= 26; $i++){

            $data = $cfg->getNested($number . ".items." . $i);

            if(!is_array($data)){
                continue;
            }

            $item = Item::get(
                $data["id"],
                $data["damage"],
                $data["count"]
            );

            if(isset($data["name"]) && $data["name"] !== ""){
                $item->setCustomName($data["name"]);
            }

            if(isset($data["nbt"]) && $data["nbt"] !== null){
                $item->setCompoundTag($data["nbt"]);
            }

            if(isset($data["enchants"])){

                foreach($data["enchants"] as $enchant){

                    if(
                        isset($enchant["id"]) &&
                        isset($enchant["level"])
                    ){

                        $e = Enchantment::getEnchantment($enchant["id"]);

                        if($e !== null){

                            $item->addEnchantment(
                                $e->setLevel($enchant["level"])
                            );
                        }
                    }
                }
            }

            $inventory->setItem($i, $item);
        }

        return $inventory;
    }

    public function saveInventoryData(Player $player, Inventory $inventory, $number){

        $cfg = new Config(
            $this->getDataFolder() .
            "players/" .
            strtolower($player->getName()) .
            ".yml",
            Config::YAML
        );

        for($i = 0; $i <= 26; $i++){

            $item = $inventory->getItem($i);

            if($item->getId() === 0){

                $cfg->setNested(
                    $number . ".items." . $i,
                    null
                );

                continue;
            }

            $data = [
                "id" => $item->getId(),
                "damage" => $item->getDamage(),
                "count" => $item->getCount(),
                "name" => method_exists($item, "hasCustomName") && $item->hasCustomName()
                    ? $item->getCustomName()
                    : "",
                "enchants" => [],
                "nbt" => method_exists($item, "hasCompoundTag") && $item->hasCompoundTag()
                    ? $item->getCompoundTag()
                    : null
            ];

            foreach($item->getEnchantments() as $enchant){

                $data["enchants"][] = [
                    "id" => $enchant->getId(),
                    "level" => $enchant->getLevel()
                ];
            }

            $cfg->setNested(
                $number . ".items." . $i,
                $data
            );
        }

        $cfg->save();
    }

    public function onInventoryClose(InventoryCloseEvent $event){

        $player = $event->getPlayer();
        $inventory = $event->getInventory();

        if(!$inventory instanceof WindowInventory){
            return;
        }

        $name = strtolower($player->getName());

        if(
            !isset($this->using[$name]) ||
            $this->using[$name] === null
        ){
            return;
        }

        $this->saveInventoryData(
            $player,
            $inventory,
            $this->using[$name]
        );

        $this->using[$name] = null;
        $this->openInventories[$name] = null;
    }

    public function onTransaction(InventoryTransactionEvent $event){

        $transaction = $event->getTransaction();

        foreach($transaction->getInventories() as $inventory){

            if(!$inventory instanceof WindowInventory){
                continue;
            }

            $holder = $inventory->getHolder();

            if(!$holder instanceof Player){
                continue;
            }

            $name = strtolower($holder->getName());

            if(!$holder->isOnGround()){

                $event->setCancelled();

                $holder->removeWindow($inventory);

                $holder->sendMessage(
                    self::PREFIX .
                    $this->config->getNested("messages.backpack_closed_air")
                );

                $this->using[$name] = null;
                $this->openInventories[$name] = null;

                return;
            }

            if(
                isset($this->using[$name]) &&
                $this->using[$name] !== null
            ){

                $this->saveInventoryData(
                    $holder,
                    $inventory,
                    $this->using[$name]
                );
            }
        }
    }
}