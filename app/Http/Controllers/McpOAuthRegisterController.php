<?php

namespace App\Http\Controllers;

use Laravel\Mcp\Server\Http\Controllers\OAuthRegisterController;

class McpOAuthRegisterController extends OAuthRegisterController
{
    protected function isValidRedirectUri(string $value): bool
    {
        if (! parent::isValidRedirectUri($value)) {
            return false;
        }

        if (parse_url($value, PHP_URL_SCHEME) !== 'cursor') {
            return true;
        }

        return parse_url($value, PHP_URL_HOST) === 'anysphere.cursor-mcp';
    }
}
