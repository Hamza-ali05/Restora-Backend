<?php

namespace App\Services\Games;

use App\Contracts\Games\GameEngine;
use App\Enums\GameType;
use InvalidArgumentException;

class GameEngineResolver
{
    public function resolve(GameType|string $type): GameEngine
    {
        $enum = $type instanceof GameType ? $type : GameType::from((string) $type);

        return match ($enum) {
            GameType::Chess => app(ChessEngine::class),
            GameType::Ludo => app(LudoEngine::class),
            GameType::Snooker => app(SnookerEngine::class),
            default => throw new InvalidArgumentException('Unknown game type'),
        };
    }
}
