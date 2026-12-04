<?php

namespace spawners\entity;

use pocketmine\network\protocol\AddItemEntityPacket;
use pocketmine\network\protocol\SetEntityDataPacket;
use pocketmine\entity\Entity;
use pocketmine\item\Item;
use pocketmine\Player;

class SpawnerDrop extends Entity {
    
    public function spawnTo(Player $player) {
        if($player !== $this and !isset($this->hasSpawned[$player->getLoaderId()])) {
            $this->hasSpawned[$player->getLoaderId()] = $player;
            $entityId = $this->getId();
            
            $pk = new AddItemEntityPacket();
            $pk->eid = $entityId;
            $pk->item = Item::get($this->namedtag["ItemId"], 0, 1);
            $pk->x = $this->x;
            $pk->y = $this->y;
            $pk->z = $this->z;
            $pk->yaw = $this->yaw;
            $pk->pitch = $this->pitch;
            $pk->speedX = 0;
            $pk->speedY = 0;
            $pk->speedZ = 0;
            $player->dataPacket($pk);
            
            $pk = new SetEntityDataPacket();
            $pk->eid = $entityId;
            $pk->metadata[Entity::DATA_NO_AI] = [Entity::DATA_TYPE_BYTE, 1];
            $player->dataPacket($pk);
        }
    }
}