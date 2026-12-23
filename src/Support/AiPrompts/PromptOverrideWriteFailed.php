<?php

namespace AnilcanCakir\MagicStarter\Support\AiPrompts;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * A database failure of a prompt write, without the prompt: a {@see QueryException} repeats the SQL
 * with every bound value, so its message would carry the body into the log.
 *
 * The cause is not chained, since a logger prints the whole chain. The driver's code and `errorInfo`
 * are kept and the type stays a PDOException, so a transaction around the write still recognises a
 * deadlock and runs again.
 */
final class PromptOverrideWriteFailed extends PDOException
{
    public function __construct(PDOException $cause)
    {
        $root = self::root($cause);

        parent::__construct('The prompt override could not be written: ' . self::reason($cause));

        $this->code = $root->getCode();
        $this->errorInfo = $root instanceof PDOException ? $root->errorInfo : null;
    }

    /**
     * What the driver said, without the SQL and its bound values.
     */
    public static function reason(PDOException $cause): string
    {
        // PostgreSQL quotes the refused row on the lines after the first.
        return Str::before(self::root($cause)->getMessage(), "\n");
    }

    private static function root(Throwable $exception): Throwable
    {
        while ($exception->getPrevious() !== null) {
            $exception = $exception->getPrevious();
        }

        return $exception;
    }
}
