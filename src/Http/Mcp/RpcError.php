<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Http\Mcp;

final class RpcError extends \RuntimeException
{
    public function __construct(
        int $code,
        string $message,
        public readonly int $status = 400,
        public readonly ?array $data = null,
    ) {
        parent::__construct($message, $code);
    }

    public static function params(): self
    {
        return new self(-32602, 'Invalid params');
    }

    public static function headers(): self
    {
        return new self(-32020, 'Header mismatch');
    }
}
