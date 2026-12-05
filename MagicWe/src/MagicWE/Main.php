<?php

/*
 * MagicWE
 * WorldEdit for PocketMine
 *
 * https://github.com/thebigsmileXD/MagicWE
 *
 * Made by @thebigsmileXD / @XenialDan and @svilex!
 * Thanks so much to @svilex for creating most of the schematics import + export code! (https://github.com/svilex/Schematic_Loader)
 * You are so awesome, dude! Couldn't have got this done without you!
 *
 * Thanks for all suggestions from you all!
 *
 * https://github.com/thebigsmileXD
 * https://github.com/svilex
 */
namespace MagicWE;

use pocketmine\Player;
use pocketmine\command\Command;
use pocketmine\utils\TextFormat;
use pocketmine\plugin\PluginBase;
use pocketmine\event\Listener;
use pocketmine\command\CommandSender;
use pocketmine\math\Vector3;
use pocketmine\level\Level;
use pocketmine\level\Position;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\item\Item;
use pocketmine\event\player\PlayerInteractEvent;

class Main extends PluginBase implements Listener{
	public $areas;
	private $pos1 = [], $pos2 = [], $copy = [], $copypos = [], $undo = [], $redo = [], $wand = [], $schematics = [];
	private static $MAX_BUILD_HEIGHT = 128;

	public function onLoad(){
		$this->getLogger()->info(TextFormat::GREEN . "MagicWE has been loaded!");
	}

	public function onEnable(){
		$this->saveResource("config.yml");
		$this->getServer()->getPluginManager()->registerEvents($this, $this);
		$this->getLogger()->info(TextFormat::GREEN . "MagicWE enabled!");
	}

	public function onCommand(CommandSender $sender, Command $command, $label, array $args){
		if($sender instanceof Player){
			switch($command){
				case "/pos1":
					{
						if(!$sender->hasPermission("magicwe.command.pos1")) return;
						$pos1x = $sender->getFloorX();
						$pos1y = $sender->getFloorY();
						$pos1z = $sender->getFloorZ();
						$this->pos1[$sender->getName()] = new Vector3($pos1x, $pos1y, $pos1z);
						if($pos1y > self::$MAX_BUILD_HEIGHT || $pos1y < 0) $sender->sendMessage(TextFormat::GOLD . "[MagicWE] Warning: You are above y:" . self::$MAX_BUILD_HEIGHT . " or below y:0");
						$sender->sendMessage("§l§b»§r§a Position 1 set as x:" . $pos1x . " y:" . $pos1y . " z:" . $pos1z);
						return true;
					}
				
				case "/pos2":
					{
						if(!$sender->hasPermission("magicwe.command.pos2")) return;
						$pos2x = $sender->getFloorX();
						$pos2y = $sender->getFloorY();
						$pos2z = $sender->getFloorZ();
						$this->pos2[$sender->getName()] = new Vector3($pos2x, $pos2y, $pos2z);
						if($pos2y > self::$MAX_BUILD_HEIGHT || $pos2y < 0) $sender->sendMessage(TextFormat::GOLD . "[MagicWE] Warning: You are above y:" . self::$MAX_BUILD_HEIGHT . " or below y:0");
						$sender->sendMessage("§l§b»§r§a Position 2 set as x:" . $pos2x . " y:" . $pos2y . " z:" . $pos2z);
						return true;
					}
				
				case "/set":
					{
						if(!$sender->hasPermission("magicwe.command.set")) return;
						if(isset($args[0])){
							if(isset($this->pos1[$sender->getName()], $this->pos2[$sender->getName()])){
								$this->fill($sender, $args[0]);
								$sender->getLevel()->doChunkGarbageCollection();
								return true;
							} else {
                                $sender->sendMessage("§l§b»§r§c Please set both pos1 and pos2 first.");
                            }
						}
						else{
							$sender->sendMessage("§l§b»§r §cUsage:§e //set <block>");
						}
						return false;
					}
				
				case "/replace":
					{
						if(!$sender->hasPermission("magicwe.command.replace")) return;
						if(isset($args[0]) && isset($args[1])){
							if(isset($this->pos1[$sender->getName()], $this->pos2[$sender->getName()])){
								$this->replace($sender, $args[0], $args[1]);
								$sender->getLevel()->doChunkGarbageCollection();
								return true;
							} else {
                                $sender->sendMessage("§l§b»§r§c Please set both pos1 and pos2 first.");
                            }
						}
						else{
							$sender->sendMessage("§l§b»§r §cUsage:§e //replace <block_to_replace> <new_block>");
						}
						return false;
					}
				
				case "/copy":
					{
						if(!$sender->hasPermission("magicwe.command.copy")) return;
						if(isset($this->pos1[$sender->getName()], $this->pos2[$sender->getName()])){
							$this->copy($sender);
							return true;
						} else {
                            $sender->sendMessage("§l§b»§r§c Please set both pos1 and pos2 first.");
                        }
						return false;
					}
				
				case "/paste":
					{
						if(!$sender->hasPermission("magicwe.command.paste")) return;
						if(isset($this->copy[$sender->getName()])){
							$this->paste($sender);
							$sender->getLevel()->doChunkGarbageCollection();
							return true;
						} else {
                            $sender->sendMessage("§l§b»§r§c Nothing to paste. Use //copy first.");
                        }
						return false;
					}
				
				case "/undo":
					{
						if(!$sender->hasPermission("magicwe.command.undo")) return;
						if(!empty($this->undo[$sender->getName()])){
							$this->undo($sender);
							$sender->getLevel()->doChunkGarbageCollection();
							return true;
						}
						else{
							$sender->sendMessage("§l§b»§r§c Nothing to undo");
						}
						return false;
					}
				
				case "/redo":
					{
						if(!$sender->hasPermission("magicwe.command.redo")) return;
						if(!empty($this->redo[$sender->getName()])){
							$this->redo($sender);
							$sender->getLevel()->doChunkGarbageCollection();
							return true;
						}
						else{
							$sender->sendMessage("§l§b»§r§c Nothing to redo");
						}
						return false;
					}
				
				case "/flip":
					{
						if(!$sender->hasPermission("magicwe.command.flip")) return;
						if(!empty($this->copy[$sender->getName()]) && isset($args[0])){
							if(!in_array($args[0], array("x", "y", "z"))) {
                                $sender->sendMessage("§l§b»§r§c Invalid argument. Usage: //flip <x|y|z>");
                                return false;
                            }
							$this->flip($sender, $args[0]);
							return true;
						}
						elseif(!isset($args[0])){
							$sender->sendMessage("§l§b»§r §cUsage:§e //flip <x|y|z>");
						}
						else{
							$sender->sendMessage("§l§b»§r§c Nothing to flip, use //copy first");
						}
						return false;
					}
				
				case "/wand":
					{
						if(!$sender->hasPermission("magicwe.command.wand")) return;
						if(empty($this->wand[$sender->getName()]) || $this->wand[$sender->getName()] === 0){
							$this->wand[$sender->getName()] = 1;
							$sender->sendMessage("§l§b»§r§a Wand tool turned ON");
						}
						else{
							$this->wand[$sender->getName()] = 0;
							$sender->sendMessage("§l§b»§r§c Wand tool toggled OFF");
						}
						return true;
					}
				
				case "/schem":
					{
						if(!$sender->hasPermission("magicwe.command.schem")) return;
						if(empty($args) || empty($args[0]) || empty($args[1])){
							$sender->sendMessage("§l§b»§r §cUsage:§e //schem <load|paste|save> <filename>");
                            return false;
						}
						elseif($args[0] === "load"){
							$this->schematics[$args[1]] = $this->loadSchematic($sender, $args[1]);
							if($this->schematics[$args[1]] instanceof SchematicLoader){
								$sender->sendMessage("§l§b»§r§a Schematic $args[1] successfully loaded into cache. Use //schem paste to paste");
								return true;
							}
							else{
								$sender->sendMessage("§l§b»§r§c Incorrect schematic file or not loaded. Use //schem load <filename> to load a schematic");
							}
							return false;
						}
						elseif($args[0] === "paste"){
							if(isset($this->schematics[$args[1]]) && $this->schematics[$args[1]] instanceof SchematicLoader){
								$success = $this->pasteSchematic($sender, $sender->getLevel(), $sender->getPosition(), $this->schematics[$args[1]]);
								if($success){
									$sender->sendMessage("§l§b»§r§a Schematic $args[1] successfully pasted");
									$sender->getLevel()->doChunkGarbageCollection();
									return true;
								}
							}
							$sender->sendMessage("§l§b»§r§c Incorrect schematic file or not loaded. Use //schem load <filename> to load a schematic");
							return false;
						}
						elseif($args[0] === "save" || $args[0] === "export"){
							if(isset($this->pos1[$sender->getName()], $this->pos2[$sender->getName()])){
								$success = $this->exportSchematic($sender, $args[1]);
								if($success){
									$sender->sendMessage("§l§b»§r§a Selection successfully saved as $args[1].schematic");
									return true;
								}
							}
							$sender->sendMessage("§l§b»§r§c Can't save as $args[1]! Maybe a file with that name already exists or you don't have write permission in this path!");
							return false;
						}
						return false;
					}

				case "/cyl":
					{
						if(!$sender->hasPermission("magicwe.command.cyl")) return;
						if(isset($args[0], $args[1])){
							$height = isset($args[2]) ? (int)$args[2] : 1;
							$this->W_cylinder($sender, $sender->getPosition(), $args[0], (int)$args[1], $height);
							$sender->getLevel()->doChunkGarbageCollection();
							return true;
						}
						else{
							$sender->sendMessage("§l§b»§r §cUsage:§e //cyl <block> <radius> [height]");
						}
						return false;
					}
			     
			    case "/sphere":
{
	if (!$sender->hasPermission("magicwe.command.sphere")) return true;

	if (isset($args[0], $args[1])) {
		$block = $args[0];
		$radius = (int)$args[1];

		$filled = true;
		if (isset($args[2])) {
			$filled = strtolower($args[2]) !== "hollow";
		}

		$this->W_sphere($sender, $sender->getPosition(), $block, $radius, $radius, $radius, $filled);
		$sender->getLevel()->doChunkGarbageCollection();
		return true;
	} else {
		$sender->sendMessage("§l§b»§r §cUsage:§e //sphere <block> <radius> [filled|hollow]");
		return false;
	}
}

				case "/hcyl":
					{
						if(!$sender->hasPermission("magicwe.command.hcyl")) return;
						if(isset($args[0], $args[1])){
							$height = isset($args[2]) ? (int)$args[2] : 1;
							$this->W_holocylinder($sender, $sender->getPosition(), $args[0], (int)$args[1], $height);
							$sender->getLevel()->doChunkGarbageCollection();
							return true;
						}
						else{
							$sender->sendMessage("§l§b»§r §cUsage:§e //hcyl <block> <radius> [height]");
						}
						return false;
					}
                
                case "/wall":
                    {
                        if (!$sender->hasPermission("magicwe.command.wall")) return false;
                        if (isset($args[0], $args[1])) {
                            $blockstring = $args[0];
                            $thickness = (int)$args[1];

                            if ($thickness <= 0) {
                                $sender->sendMessage("§l§b»§r§c Thickness must be a positive number.");
                                return false;
                            }

                            if (isset($args[2]) && isset($args[3])) {
                                $range = (int)$args[2];
                                $height = (int)$args[3];
                                $this->W_boxwall_ranged($sender, $sender->getPosition(), $blockstring, $thickness, $range, $height);
                            } else {
                                if (isset($this->pos1[$sender->getName()], $this->pos2[$sender->getName()])) {
                                    $this->W_boxwall($sender, $blockstring, $thickness);
                                } else {
                                    $sender->sendMessage("§l§b»§r §cUsage:§e //wall <block> <thickness> or //wall <block> <thickness> <range> <height>");
                                    $sender->sendMessage("§l§b»§r§c For the first usage, please set both pos1 and pos2 first.");
                                    return false;
                                }
                            }
                            $sender->getLevel()->doChunkGarbageCollection();
                            return true;
                        } else {
                            $sender->sendMessage("§l§b»§r §cUsage:§e //wall <block> <thickness> or //wall <block> <thickness> <range> <height>");
                        }
                        return false;
                    }

                case "/up":
                    {
                        if (!$sender->hasPermission("magicwe.command.up")) return false;
                        if (isset($args[0], $args[1])) {
                            $blockstring = $args[0];
                            $height = (int)$args[1];

                            if ($height <= 0) {
                                $sender->sendMessage("§l§b»§r§c Height must be a positive number.");
                                return false;
                            }
                            
                            if (isset($this->pos1[$sender->getName()], $this->pos2[$sender->getName()])) {
                                $this->W_up_region($sender, $blockstring, $height);
                            } else {
                                $this->W_up($sender, $sender->getPosition(), $blockstring, $height);
                            }
                            $sender->getLevel()->doChunkGarbageCollection();
                            return true;
                        } else {
                            $sender->sendMessage("§l§b»§r §cUsage:§e //up <block> <height>");
                        }
                        return false;
                    }
				
				case "/help":
					{
if (!$sender->hasPermission("magicwe.command.help")) return false;
$sender->sendMessage("§l§bMagicWE §r§8Commands:");
$sender->sendMessage("§8»§r§e //pos1 §8-§b Set position 1");
$sender->sendMessage("§8»§r§e //pos2 §8-§b Set position 2");
$sender->sendMessage("§8»§r§e //set <block> §8-§b Fill selection with a block");
$sender->sendMessage("§8»§r§e //replace <block_to_replace> <new_block> §8-§b Replace blocks in selection");
$sender->sendMessage("§8»§r§e //copy §8-§b Copy selection");
$sender->sendMessage("§8»§r§e //paste §8-§b Paste clipboard");
$sender->sendMessage("§8»§r§e //undo §8-§b Undo last action");
$sender->sendMessage("§8»§r§e //redo §8-§b Redo last undone action");
$sender->sendMessage("§8»§r§e //flip <x|y|z> §8-§b Flip clipboard");
$sender->sendMessage("§8»§r§e //wand §8-§b Toggle wand tool");
$sender->sendMessage("§8»§r§e //schem <load|paste|save> <filename> §8-§b Manage schematics");
$sender->sendMessage("§8»§r§e //cyl <block> <radius> [height] §8-§b Create a filled cylinder");
$sender->sendMessage("§8»§r§e //hcyl <block> <radius> [height] §8-§b Create a hollow cylinder");
$sender->sendMessage("§8»§r§e //sphere <block> <radius> [filled|hollow] §8-§b Create a sphere");
$sender->sendMessage("§8»§r§e //wall <block> <thickness> [range] [height] §8-§b Create a wall");
$sender->sendMessage("§8»§r§e //up <block> <height> §8-§b Build upward column or region");
						return true;
					}
				default:
					{
						return false;
					}
			}
		}
		else{
			$sender->sendMessage("§l§b»§r§c This command must be used in-game");
		}
		return false;
	}

	public function wandPos1(BlockBreakEvent $event){
		$sender = $event->getPlayer();
		$block = $event->getBlock();
		if($sender->hasPermission("magicwe.command.wand") && $sender->getInventory()->getItemInHand()->getId() === Item::WOODEN_AXE && $this->wand[$sender->getName()] === 1){
			if($block->y > self::$MAX_BUILD_HEIGHT || $block->y < 0) $sender->sendMessage(TextFormat::GOLD . "[MagicWE] Warning: You are above y:" . self::$MAX_BUILD_HEIGHT . " or below y:0");
			$this->pos1[$sender->getName()] = $block;
			$sender->sendMessage("§l§b»§r§a Position 1 set as x:" . $block->x . " y:" . $block->y . " z:" . $block->z);
			$event->setCancelled();
		}
	}

	public function wandPos2(PlayerInteractEvent $event){
		if($event->getAction() !== PlayerInteractEvent::RIGHT_CLICK_BLOCK) return;
		$sender = $event->getPlayer();
		$block = $event->getBlock();
		if($sender->hasPermission("magicwe.command.wand") && $sender->getInventory()->getItemInHand()->getId() === Item::WOODEN_AXE && $this->wand[$sender->getName()] === 1){
			if($block->y > self::$MAX_BUILD_HEIGHT || $block->y < 0) $sender->sendMessage(TextFormat::GOLD . "[MagicWE] Warning: You are above y:" . self::$MAX_BUILD_HEIGHT . " or below y:0");
			$this->pos2[$sender->getName()] = $block;
			$sender->sendMessage("§l§b»§r§a Position 2 set as x:" . $block->x . " y:" . $block->y . " z:" . $block->z);
			$event->setCancelled();
		}
	}

	public function fill(Player $player, $blockarg){
		$changed = 0;
		$time = microtime(TRUE);
		if(empty($blockarg) && $blockarg !== "0") return false;
		$level = $player->getLevel();
		$blocks = explode(",", $blockarg);
		$pos1 = $this->pos1[$player->getName()];
		$pos2 = $this->pos2[$player->getName()];
		$pos = new Vector3(min($pos1->x, $pos2->x), min($pos1->y, $pos2->y), min($pos1->z, $pos2->z));
		if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
		$undoindex = count(array_keys($this->undo[$player->getName()]));
		$this->undo[$player->getName()][$undoindex] = [];
		for($x = $pos->x; $x <= max($pos1->x, $pos2->x); $x++){
			for($y = $pos->y; $y <= max($pos1->y, $pos2->y); $y++){
				if($y > self::$MAX_BUILD_HEIGHT || $y < 0) continue;
				for($z = $pos->z; $z <= max($pos1->z, $pos2->z); $z++){
					if(!$level->isChunkLoaded($x >> 4, $z >> 4)) $level->loadChunk($x >> 4, $z >> 4, true);
					array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($vec = new Vector3($x, $y, $z)));
					$blockstring = $blocks[array_rand($blocks, 1)];
					$block = Item::fromString($blockstring)->getBlock();
					if($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")){
						$player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
						$player->sendMessage("§l§b»§r§c Fill failed.");
						return;
					}
					if($level->setBlock($vec, $block, false, false)) $changed++;
				}
			}
		}
		$player->sendMessage("§l§b»§r§a Fill succeed, took " . round((microtime(TRUE) - $time), 2) . "s, " . $changed . " Blocks changed.");
	}

	public function replace(Player $player, $blockarg1, $blockarg2){
		$changed = 0;
		$time = microtime(TRUE);
		if((empty($blockarg1) && $blockarg1 !== "0") || (empty($blockarg2) && $blockarg2 !== "0")) return false;
		$level = $player->getLevel();
		$blocks1 = explode(",", $blockarg1);
		$blocks2 = explode(",", $blockarg2);
		$pos1 = $this->pos1[$player->getName()];
		$pos2 = $this->pos2[$player->getName()];
		$pos = new Vector3(min($pos1->x, $pos2->x), min($pos1->y, $pos2->y), min($pos1->z, $pos2->z));
		if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
		$undoindex = count(array_keys($this->undo[$player->getName()]));
		$this->undo[$player->getName()][$undoindex] = [];
		for($x = $pos->x; $x <= max($pos1->x, $pos2->x); $x++){
			for($y = $pos->y; $y <= max($pos1->y, $pos2->y); $y++){
				if($y > self::$MAX_BUILD_HEIGHT || $y < 0) continue;
				for($z = $pos->z; $z <= max($pos1->z, $pos2->z); $z++){
					if(!$level->isChunkLoaded($x >> 4, $z >> 4)) $level->loadChunk($x >> 4, $z >> 4, true);
					array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($vec = new Vector3($x, $y, $z)));
					foreach($blocks1 as $blockstring1){
						$blocka = Item::fromString($blockstring1)->getBlock();
						if($blocka->getId() === 0 && !(strtolower(explode(":", $blockstring1)[0]) == "air" || explode(":", $blockstring1)[0] == "0")){
							$player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring1 . '", aborting');
							$player->sendMessage("§l§b»§r§c Replace failed.");
							return;
						}
						$block1 = $blocka->getId();
						$meta1 = (explode(":", $blockstring1)[1]??false);
						if($level->getBlockIdAt($x, $y, $z) == $block1 && ($meta1 === false || $level->getBlockDataAt($x, $y, $z) == $meta1)){
							$blockstring2 = $blocks2[array_rand($blocks2, 1)];
							$blockb = Item::fromString($blockstring2)->getBlock();
							if($blockb->getId() === 0 && !(strtolower(explode(":", $blockstring2)[0]) == "air" || explode(":", $blockstring2)[0] == "0")){
								$player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring2 . '", aborting');
								$player->sendMessage("§l§b»§r§c Replace failed.");
								return;
							}
							if($level->setBlock($vec, $blockb, false, false)) $changed++;
						}
					}
				}
			}
		}
		$player->sendMessage("§l§b»§r§a Replace succeed, took " . round((microtime(TRUE) - $time), 2) . "s, " . $changed . " Blocks changed.");
	}

	public function copy(Player $player){
		$level = $player->getLevel();
		$pos1 = $this->pos1[$player->getName()];
		$pos2 = $this->pos2[$player->getName()];
		$pos = new Vector3(min($pos1->x, $pos2->x), min($pos1->y, $pos2->y), min($pos1->z, $pos2->z));
		$this->copy[$player->getName()] = [];
		$this->copypos[$player->getName()] = $pos->subtract($player->getPosition()->floor());
		for($x = 0; $x <= abs($pos1->x - $pos2->x); $x++){
			for($y = 0; $y <= abs($pos1->y - $pos2->y); $y++){
				if($y > self::$MAX_BUILD_HEIGHT || $y < 0) continue;
				for($z = 0; $z <= abs($pos1->z - $pos2->z); $z++){
					$this->copy[$player->getName()][$x][$y][$z] = $level->getBlock($pos->add($x, $y, $z));
				}
			}
		}
		$player->sendMessage("§l§b»§r§a Copying succeed.");
	}

	public function paste(Player $player){
    $time = microtime(TRUE);
    $level = $player->getLevel();
    $relativePos = isset($this->copypos[$player->getName()]) ? $this->copypos[$player->getName()] : new Vector3(0, 0, 0);
    $pos = $player->getPosition()->add($relativePos);

    if (!isset($this->copy[$player->getName()]) || empty($this->copy[$player->getName()])) {
        $player->sendMessage("§l§b»§r§c Nothing to paste. Use //copy first.");
        return;
    }

    if (!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
    $undoindex = count($this->undo[$player->getName()]);
    $this->undo[$player->getName()][$undoindex] = [];

    $x_size = count($this->copy[$player->getName()]);
    $y_size = count($this->copy[$player->getName()][0]);
    $z_size = count($this->copy[$player->getName()][0][0]);

    for ($x = 0; $x < $x_size; $x++) {
        for ($y = 0; $y < $y_size; $y++) {
            $targetY = $pos->y + $y;
            if ($targetY > self::$MAX_BUILD_HEIGHT || $targetY < 0) continue;

            for ($z = 0; $z < $z_size; $z++) {
                $blockToPaste = $this->copy[$player->getName()][$x][$y][$z];

                if ($blockToPaste->getId() === 0) continue;

                if (!$level->isChunkLoaded(($pos->x + $x) >> 4, ($pos->z + $z) >> 4)) {
                    $level->loadChunk(($pos->x + $x) >> 4, ($pos->z + $z) >> 4, true);
                }

                $targetBlock = new Vector3($pos->x + $x, $targetY, $pos->z + $z);
                $this->undo[$player->getName()][$undoindex][] = $level->getBlock($targetBlock);

                $level->setBlockIdAt($targetBlock->x, $targetBlock->y, $targetBlock->z, $blockToPaste->getId());
                $level->setBlockDataAt($targetBlock->x, $targetBlock->y, $targetBlock->z, $blockToPaste->getDamage());
            }
        }
    }

    $player->sendMessage("§l§b»§r§a Pasting succeed, took " . round((microtime(TRUE) - $time), 2) . "s");
}

	public function undo(Player $player){
		$time = microtime(TRUE);
		$level = $player->getLevel();
		if(!isset($this->undo[$player->getName()]) || empty($this->undo[$player->getName()])) {
			$player->sendMessage("§l§b»§r§c Nothing to undo.");
			return;
		}
		$undo = array_pop($this->undo[$player->getName()]);
		foreach($undo as $block){
			if(!$level->isChunkLoaded($block->x >> 4, $block->z >> 4)) $level->loadChunk($block->x >> 4, $block->z >> 4, true);
			$level->setBlockIdAt($block->x, $block->y, $block->z, $block->getId());
			$level->setBlockDataAt($block->x, $block->y, $block->z, $block->getDamage());
		}
		$this->redo[$player->getName()][] = $undo;
		$player->sendMessage("§l§b»§r§a Undo succeed, took " . round((microtime(TRUE) - $time), 2) . "s");
	}

	public function redo(Player $player){
		$time = microtime(TRUE);
		$level = $player->getLevel();
		if(!isset($this->redo[$player->getName()]) || empty($this->redo[$player->getName()])) {
			$player->sendMessage("§l§b»§r§c Nothing to redo.");
			return;
		}
		$redo = array_pop($this->redo[$player->getName()]);
		foreach($redo as $block){
            if(!$level->isChunkLoaded($block->x >> 4, $block->z >> 4)) $level->loadChunk($block->x >> 4, $block->z >> 4, true);
			$level->setBlockIdAt($block->x, $block->y, $block->z, $block->getId());
			$level->setBlockDataAt($block->x, $block->y, $block->z, $block->getDamage());
		}
		$this->undo[$player->getName()][] = $redo;
		$player->sendMessage("§l§b»§r§a Redo succeed, took " . round((microtime(TRUE) - $time), 2) . "s");
	}

	public function flip(Player $player, $xyz){
		if (!isset($this->copy[$player->getName()]) || empty($this->copy[$player->getName()])) {
            $player->sendMessage("§l§b»§r§c Nothing to flip, use //copy first.");
            return false;
        }

		if($xyz === "x"){
			$this->copy[$player->getName()] = array_reverse($this->copy[$player->getName()]);
		}
		elseif($xyz === "y"){
			foreach($this->copy[$player->getName()] as $x_slice_key => $x_slice){
				$this->copy[$player->getName()][$x_slice_key] = array_reverse($x_slice);
			}
		}
		elseif($xyz === "z"){
			foreach($this->copy[$player->getName()] as $x_slice_key => $x_slice){
				foreach($x_slice as $y_slice_key => $y_slice){
					$this->copy[$player->getName()][$x_slice_key][$y_slice_key] = array_reverse($y_slice);
				}
			}
		}
		else {
			$player->sendMessage("§l§b»§r§c Invalid axis. Use 'x', 'y', or 'z'.");
			return false;
		}
		$player->sendMessage("§l§b»§r§a Clipboard flipped on $xyz-Axis");
        return true;
	}
	
	public function W_sphere(Player $player, Position $pos, $blockstring, $radiusX, $radiusY, $radiusZ, $filled = true, &$output = null) {
    $changed = 0;
    $time = microtime(true);

    $block = Item::fromString($blockstring)->getBlock();
    if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
        $player->sendMessage("§l§b»§r§c No such block/item found: \"$blockstring\", aborting");
        $player->sendMessage("§l§b»§r§c Creating sphere failed.");
        return;
    }

    $level = $pos->getLevel();

    if (!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
    $undoindex = count($this->undo[$player->getName()]);
    $this->undo[$player->getName()][$undoindex] = [];

    $radiusX += 0.5;
    $radiusY += 0.5;
    $radiusZ += 0.5;

    $invRadiusX = 1 / $radiusX;
    $invRadiusY = 1 / $radiusY;
    $invRadiusZ = 1 / $radiusZ;

    $ceilRadiusX = (int) ceil($radiusX);
    $ceilRadiusY = (int) ceil($radiusY);
    $ceilRadiusZ = (int) ceil($radiusZ);

    $recorded = [];

    $nextXn = 0;
    $breakX = false;

    for ($x = 0; $x <= $ceilRadiusX && !$breakX; ++$x) {
        $xn = $nextXn;
        $nextXn = ($x + 1) * $invRadiusX;
        $nextYn = 0;
        $breakY = false;

        for ($y = 0; $y <= $ceilRadiusY && !$breakY; ++$y) {
            $yn = $nextYn;
            $nextYn = ($y + 1) * $invRadiusY;
            $nextZn = 0;
            $breakZ = false;

            for ($z = 0; $z <= $ceilRadiusZ; ++$z) {
                $zn = $nextZn;
                $nextZn = ($z + 1) * $invRadiusZ;

                $distanceSq = $xn * $xn + $yn * $yn + $zn * $zn;
                if ($distanceSq > 1) {
                    if ($z === 0) {
                        if ($y === 0) {
                            $breakX = true;
                            $breakY = true;
                        } else {
                            $breakY = true;
                        }
                    }
                    break;
                }

                if (!$filled) {
                    if (
                        ($nextXn * $nextXn + $yn * $yn + $zn * $zn) <= 1 &&
                        ($xn * $xn + $nextYn * $nextYn + $zn * $zn) <= 1 &&
                        ($xn * $xn + $yn * $yn + $nextZn * $nextZn) <= 1
                    ) {
                        continue;
                    }
                }

                $positions = [
                    [$x, $y, $z], [-$x, $y, $z], [$x, -$y, $z], [$x, $y, -$z],
                    [-$x, -$y, $z], [$x, -$y, -$z], [-$x, $y, -$z], [-$x, -$y, -$z]
                ];

                foreach ($positions as $p) {
                    $bx = (int) round($pos->x + $p[0]);
                    $by = (int) round($pos->y + $p[1]);
                    $bz = (int) round($pos->z + $p[2]);
                    $hash = "$bx:$by:$bz";

                    if (!isset($recorded[$hash])) {
                        $recorded[$hash] = true;
                        $target = new Position($bx, $by, $bz, $level);

                        // Record for undo
                        $this->undo[$player->getName()][$undoindex][] = $level->getBlock($target);

                        // Place the block
                        if ($level->setBlock($target, $block, false, false)) {
                            $changed++;
                        }
                    }
                }
            }
        }
    }

    $player->sendMessage("§l§b»§r§a Creating sphere succeeded, took " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
}

	public function W_cylinder(Player $player, Position $pos, $blockstring, $radius, $height) {
    $changed = 0;
    $time = microtime(true);
    $block = Item::fromString($blockstring)->getBlock();

    if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
        $player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
        $player->sendMessage("§l§b»§r§c Creating cylinder failed.");
        return;
    }

    $level = $pos->getLevel();

    // Add this block to initialize undo
    if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
    $undoindex = count(array_keys($this->undo[$player->getName()]));
    $this->undo[$player->getName()][$undoindex] = [];

    $cx = (int)$pos->x;
    $cz = (int)$pos->z;
    $cy = (int)$pos->y;

    for ($x = -$radius; $x <= $radius; $x++) {
        for ($z = -$radius; $z <= $radius; $z++) {
            $distance = sqrt($x * $x + $z * $z);
            if ($distance <= $radius + 0.5) {
                for ($y = 0; $y < $height; $y++) {
                    $target = new Position($cx + $x, $cy + $y, $cz + $z, $level);
                    // Add this line to record the original block
                    array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($target));
                    if ($level->setBlock($target, $block, false, false)) {
                        $changed++;
                    }
                }
            }
        }
    }

    $player->sendMessage("§l§b»§r§a Cylinder created in " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
}

	public function W_holocylinder(Player $player, Position $pos, $blockstring, $radius, $height) {
    $changed = 0;
    $time = microtime(true);
    $block = Item::fromString($blockstring)->getBlock();

    if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
        $player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
        $player->sendMessage("§l§b»§r§c Creating hollow cylinder failed.");
        return;
    }

    $level = $pos->getLevel();

    // Add this block to initialize undo
    if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
    $undoindex = count(array_keys($this->undo[$player->getName()]));
    $this->undo[$player->getName()][$undoindex] = [];

    $cx = (int)$pos->x;
    $cz = (int)$pos->z;
    $cy = (int)$pos->y;

    $points = $this->getCircleEdgePoints($cx, $cz, $radius);

    foreach ($points as $point) {
        for ($y = 0; $y < $height; $y++) {
            $target = new Position($point[0], $cy + $y, $point[1], $level);
            // Add this line to record the original block
            array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($target));
            if ($level->setBlock($target, $block, false, false)) {
                $changed++;
            }
        }
    }

    $player->sendMessage("§l§b»§r§a Hollow cylinder created in " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
}

private function getCircleEdgePoints($cx, $cz, $radius) {
    $points = [];

    for ($x = -$radius; $x <= $radius; $x++) {
        for ($z = -$radius; $z <= $radius; $z++) {
            $distance = sqrt($x * $x + $z * $z);
            if (abs($distance - $radius) < 0.5) {
                $points[] = [$cx + $x, $cz + $z];
            }
        }
    }

    return $points;
}

public function W_boxwall(Player $player, $blockstring, $thickness) {
    $changed = 0;
    $time = microtime(true);
    $block = Item::fromString($blockstring)->getBlock();

    if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
        $player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
        $player->sendMessage("§l§b»§r§c Creating box wall failed.");
        return;
    }

    $level = $player->getLevel();
    $pos1 = $this->pos1[$player->getName()];
    $pos2 = $this->pos2[$player->getName()];

    $minX = min($pos1->x, $pos2->x);
    $maxX = max($pos1->x, $pos2->x);
    $minY = min($pos1->y, $pos2->y);
    $maxY = max($pos1->y, $pos2->y);
    $minZ = min($pos1->z, $pos2->z);
    $maxZ = max($pos1->z, $pos2->z);

    if (!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
    $undoindex = count($this->undo[$player->getName()]);
    $this->undo[$player->getName()][$undoindex] = [];

    for ($x = $minX; $x <= $maxX; $x++) {
        for ($y = $minY; $y <= $maxY; $y++) {
            if ($y < 0 || $y > self::$MAX_BUILD_HEIGHT) continue;
            for ($z = $minZ; $z <= $maxZ; $z++) {

$isOnEdgeX = ($x < $minX + $thickness || $x >= $maxX - $thickness + 1);
$isOnEdgeZ = ($z < $minZ + $thickness || $z >= $maxZ - $thickness + 1);
$isSideWall = ($isOnEdgeX || $isOnEdgeZ) && !(
    $x >= $minX + $thickness && $x <= $maxX - $thickness &&
    $z >= $minZ + $thickness && $z <= $maxZ - $thickness
);
                if ($isSideWall) {
                    if (!$level->isChunkLoaded($x >> 4, $z >> 4)) $level->loadChunk($x >> 4, $z >> 4, true);
                    $target = new Position($x, $y, $z, $level);
                    array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($target)); // Add this line
                    if ($level->setBlock($target, $block, false, false)) {
                        $changed++;
                    }
                }
            }
        }
    }

    $player->sendMessage("§l§b»§r§a Box wall created in " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
}

    public function W_boxwall_ranged(Player $player, Position $pos, $blockstring, $thickness, $range, $height) {
    $changed = 0;
    $time = microtime(true);
    $block = Item::fromString($blockstring)->getBlock();

    if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
        $player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
        $player->sendMessage("§l§b»§r§c Creating ranged box wall failed.");
        return;
    }

    $level = $pos->getLevel();
    $cx = (int)$pos->x;
    $cy = (int)$pos->y;
    $cz = (int)$pos->z;

    if (!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
    $undoindex = count($this->undo[$player->getName()]);
    $this->undo[$player->getName()][$undoindex] = [];

    $minX = $cx - $range;
    $maxX = $cx + $range;
    $minZ = $cz - $range;
    $maxZ = $cz + $range;

    for ($x = $minX; $x <= $maxX; $x++) {
        for ($z = $minZ; $z <= $maxZ; $z++) {
            $isOnEdgeX = ($x < $minX + $thickness || $x >= $maxX - $thickness + 1);
            $isOnEdgeZ = ($z < $minZ + $thickness || $z >= $maxZ - $thickness + 1);

            if (($isOnEdgeX || $isOnEdgeZ) && !($isOnEdgeX && $isOnEdgeZ)) {
                for ($y = 0; $y < $height; $y++) {
                    $targetY = $cy + $y;
                    if ($targetY < 0 || $targetY > self::$MAX_BUILD_HEIGHT) continue;

                    if (!$level->isChunkLoaded($x >> 4, $z >> 4)) $level->loadChunk($x >> 4, $z >> 4, true);
                    $target = new Position($x, $targetY, $z, $level);
                    array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($target));

                    if ($level->setBlock($target, $block, false, false)) {
                        $changed++;
                    }
                }
            }
        }
    }

    $player->sendMessage("§l§b»§r§a Ranged box wall created in " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
}

    public function W_up(Player $player, Position $pos, $blockstring, $height) {
        $changed = 0;
        $time = microtime(true);
        $block = Item::fromString($blockstring)->getBlock();

        if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
            $player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
            $player->sendMessage("§l§b»§r§c Creating upward column failed.");
            return;
        }

        $level = $pos->getLevel();
        $cx = (int)$pos->x;
        $cy = (int)$pos->y;
        $cz = (int)$pos->z;

        if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
        $undoindex = count(array_keys($this->undo[$player->getName()]));
        $this->undo[$player->getName()][$undoindex] = [];

        for ($y = 1; $y <= $height; $y++) {
            $targetY = $cy + $y;
            if ($targetY < 0 || $targetY > self::$MAX_BUILD_HEIGHT) continue;

            if(!$level->isChunkLoaded($cx >> 4, $cz >> 4)) $level->loadChunk($cx >> 4, $cz >> 4, true);
            $target = new Position($cx, $targetY, $cz, $level);
            array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($target));

            if ($level->setBlock($target, $block, false, false)) {
                $changed++;
            }
        }
        $player->sendMessage("§l§b»§r§a Upward column created in " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
    }

    public function W_up_region(Player $player, $blockstring, $height) {
        $changed = 0;
        $time = microtime(true);
        $block = Item::fromString($blockstring)->getBlock();

        if ($block->getId() === 0 && !(strtolower(explode(":", $blockstring)[0]) == "air" || explode(":", $blockstring)[0] == "0")) {
            $player->sendMessage(TextFormat::RED . '[MagicWE] No such block/item found: "' . $blockstring . '", aborting');
            $player->sendMessage("§l§b»§r§c Creating upward region failed.");
            return;
        }

        $level = $player->getLevel();
        $pos1 = $this->pos1[$player->getName()];
        $pos2 = $this->pos2[$player->getName()];

        $minX = min($pos1->x, $pos2->x);
        $maxX = max($pos1->x, $pos2->x);
        $minZ = min($pos1->z, $pos2->z);
        $maxZ = max($pos1->z, $pos2->z);
        $startY = max($pos1->y, $pos2->y) + 1;

        if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
        $undoindex = count(array_keys($this->undo[$player->getName()]));
        $this->undo[$player->getName()][$undoindex] = [];

        for ($x = $minX; $x <= $maxX; $x++) {
            for ($z = $minZ; $z <= $maxZ; $z++) {
                for ($y_offset = 0; $y_offset < $height; $y_offset++) {
                    $targetY = $startY + $y_offset;
                    if ($targetY < 0 || $targetY > self::$MAX_BUILD_HEIGHT) continue;

                    if(!$level->isChunkLoaded($x >> 4, $z >> 4)) $level->loadChunk($x >> 4, $z >> 4, true);
                    $target = new Position($x, $targetY, $z, $level);
                    array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($target));

                    if ($level->setBlock($target, $block, false, false)) {
                        $changed++;
                    }
                }
            }
        }
        $player->sendMessage("§l§b»§r§a Upward region created in " . round((microtime(true) - $time), 2) . "s, $changed blocks changed.");
    }

	public function pasteSchematic(Player $player, Level $level, Position $loc, SchematicLoader $schematic){
		$blocks = $schematic->getBlocksArray();
		if(!isset($this->undo[$player->getName()])) $this->undo[$player->getName()] = [];
		$undoindex = count(array_keys($this->undo[$player->getName()]));
		$this->undo[$player->getName()][$undoindex] = [];
		foreach($blocks as $block){
			if($block[1] > self::$MAX_BUILD_HEIGHT) continue;
			if(!$level->isChunkLoaded($block[0] >> 4, $block[2] >> 4)) $level->loadChunk($block[0] >> 4, $block[2] >> 4, true);
			$blockloc = $loc->add($block[0], $block[1], $block[2]);
            if ($blockloc->y < 0 || $blockloc->y > self::$MAX_BUILD_HEIGHT) continue;

			array_push($this->undo[$player->getName()][$undoindex], $level->getBlock($blockloc));
			$level->setBlockIdAt($blockloc->getX(), $blockloc->getY(), $blockloc->getZ(), $block[3]);
			$level->setBlockDataAt($blockloc->getX(), $blockloc->getY(), $blockloc->getZ(), $block[4]);
		}
		return true;
	}

	public function loadSchematic(Player $player, $file){
		$path = $this->getDataFolder() . "/schematics/" . $file . ".schematic";
		return new SchematicLoader($this, $path);
	}

	public function exportSchematic(Player $sender, $filename){
		$blocks = '';
		$data = '';
		$pos1 = $this->pos1[$sender->getName()];
		$pos2 = $this->pos2[$sender->getName()];
		$origin = new Vector3(min($pos1->x, $pos2->x), min($pos1->y, $pos2->y), min($pos1->z, $pos2->z));
		$w = abs($pos1->x - $pos2->x) + 1;
		$h = abs($pos1->y - $pos2->y) + 1;
		$l = abs($pos1->z - $pos2->z) + 1;
		$blocks = '';
		$data = '';
		for($y = 0; $y < $h; $y++){
			for($z = 0; $z < $l; $z++){
				for($x = 0; $x < $w; $x++){
					$block = $sender->getLevel()->getBlock($origin->add($x, $y, $z));
					$id = $block->getId();
					$damage = $block->getDamage();
					switch($id){
						case 158:
							$id = 126;
							break;
						case 157:
							$id = 125;
							break;
						case 126:
							$id = 157;
							break;
						case 85:
							switch($damage){
								case 1:
									$id = 188;
									$damage = 0;
									break;
								case 2:
									$id = 189;
									$damage = 0;
									break;
								case 3:
									$id = 190;
									$damage = 0;
									break;
								case 4:
									$id = 191;
									$damage = 0;
									break;
								case 5:
									$id = 192;
									$damage = 0;
									break;
								default:
									$damage = 0;
									break;
							}
							break;
						default:
							break;
					}
					$blocks .= chr($id);
					$data .= chr($damage);
				}
			}
		}
		$schematic = new SchematicExporter($blocks, $data, $w, $l, $h);
		return $schematic->saveSchematic($this->getDataFolder() . "/schematics/" . $filename . ".schematic");
	}
}