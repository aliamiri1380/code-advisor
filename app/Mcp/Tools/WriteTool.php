<?php

namespace App\Mcp\Tools;

use App\Models\User;

abstract class WriteTool extends GatewayTool
{
    public function shouldRegister(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->tokenCan('write') && $user->tokenCan('read');
    }
}
