<?php

namespace App\Models;

use Laravel\Passkeys\Passkey as BasePasskey;
use MongoDB\Laravel\Eloquent\DocumentModel;

/**
 * The package's passkey model, stored as a MongoDB document.
 */
class Passkey extends BasePasskey
{
    use DocumentModel;

    protected $keyType = 'string';
}
