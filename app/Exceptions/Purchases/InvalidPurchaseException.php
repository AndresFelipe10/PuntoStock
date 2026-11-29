<?php

namespace App\Exceptions\Purchases;

use Exception;

class InvalidPurchaseException extends Exception
{
    public function __construct(
        string $message = 'La operación sobre la compra a proveedor es inválida.',
        int $code = 0,
        ?Exception $previous = null
    ) {
        parent::__construct($message, $code, $previous);
    }
}
