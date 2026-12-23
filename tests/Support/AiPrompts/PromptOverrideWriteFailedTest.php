<?php

namespace AnilcanCakir\MagicStarter\Tests\Support\AiPrompts;

use AnilcanCakir\MagicStarter\Support\AiPrompts\PromptOverrideWriteFailed;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Locks what a failed prompt write tells its caller: the driver's reason and state, and no text of
 * the prompt, wherever a database or the framework repeats it.
 */
class PromptOverrideWriteFailedTest extends TestCase
{
    public function test_it_keeps_the_reason_and_the_state_and_drops_every_copy_of_the_body(): void
    {
        // PostgreSQL adds the refused row, and Laravel the SQL with its bindings.
        $driver = new PDOException(
            "SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"key\"\n"
                . 'DETAIL:  Failing row contains (1, null, Secret wording.).',
        );
        $driver->errorInfo = ['23502', 7, 'ERROR'];
        $query = new QueryException('pgsql', 'insert into t (body) values (?)', ['Secret wording.'], $driver);

        $failure = new PromptOverrideWriteFailed(new DeadlockException($query->getMessage(), 0, $query));

        $this->assertSame(
            'The prompt override could not be written: '
                . 'SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "key"',
            $failure->getMessage(),
        );
        $this->assertNull($failure->getPrevious());
        $this->assertSame(['23502', 7, 'ERROR'], $failure->errorInfo);
        $this->assertSame($driver->getCode(), $failure->getCode());
    }
}
