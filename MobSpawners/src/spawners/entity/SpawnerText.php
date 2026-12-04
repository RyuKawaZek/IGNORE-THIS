<?php

namespace spawners\entity;

use pocketmine\entity\Human;
use pocketmine\entity\Entity;
use pocketmine\network\protocol\AddPlayerPacket;
use pocketmine\Player;

class SpawnerText extends Human {

    // FIX: PM2 uses getSaveId() to resolve the class from the registry.
    // Human defines its own save name ("Human"), which shadows the alias
    // "MachineText" we registered. Overriding getSaveId() forces PM2 to
    // look up THIS class by its registered save name instead of Human's.
    public function getSaveId() {
        return "MachineText";
    }

    // FIX: getName() is used internally in several PM2 Entity paths.
    // Returning our own name prevents it from falling through to Human's.
    public function getName() {
        return "MachineText";
    }

    public function spawnTo(Player $player) {
        if ($player !== $this && !isset($this->hasSpawned[$player->getLoaderId()])) {
            $this->hasSpawned[$player->getLoaderId()] = $player;
            $uuid     = $this->getUniqueId();
            $entityId = $this->getId();

            $pk           = new AddPlayerPacket();
            $pk->uuid     = $uuid;
            $pk->username = "";
            $pk->eid      = $entityId;
            $pk->x        = $this->x;
            $pk->y        = $this->y;
            $pk->z        = $this->z;
            $pk->yaw      = $this->yaw;
            $pk->pitch    = $this->pitch;
            $pk->item     = $this->getInventory()->getItemInHand();
            $title        = $this->getDataProperty(2);

            $pk->metadata = [
                2                        => [4, $this->getDataProperty(2)],
                Entity::DATA_FLAGS       => [Entity::DATA_TYPE_BYTE, (1 << Entity::DATA_FLAG_INVISIBLE)],
                3                        => [0, $this->getDataProperty(3)],
                15                       => [0, 1],
                23                       => [7, -1],
                24                       => [0, 0],
                Entity::DATA_NAMETAG     => [Entity::DATA_TYPE_STRING, $title],
            ];

            $player->dataPacket($pk);
            $this->inventory->sendArmorContents($player);
        }
    }
}
