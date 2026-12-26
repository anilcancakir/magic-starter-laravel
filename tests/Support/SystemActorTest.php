<?php

namespace AnilcanCakir\MagicStarter\Tests\Support;

use AnilcanCakir\MagicStarter\Support\SystemActor;
use AnilcanCakir\MagicStarter\Tests\TestCase;

/**
 * The system actor names who acted and must never pass for somebody who signs in.
 */
final class SystemActorTest extends TestCase
{
    public function test_it_holds_no_identifier_and_no_credential(): void
    {
        $actor = new SystemActor;
        $actor->setRememberToken('ignored');

        $this->assertNull($actor->getAuthIdentifier());
        $this->assertSame(
            ['id', 'password', '', '', ''],
            [
                $actor->getAuthIdentifierName(),
                $actor->getAuthPasswordName(),
                $actor->getAuthPassword(),
                $actor->getRememberToken(),
                $actor->getRememberTokenName(),
            ],
        );
    }
}
