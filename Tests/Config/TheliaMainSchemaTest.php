<?php

declare(strict_types=1);

namespace CommerceAgents\Tests\Config;

use PHPUnit\Framework\TestCase;

/**
 * A fresh install creates the tables from Config/TheliaMain.sql only: the files of Config/update/ run on an
 * update, never on an install. A table that schema.xml declares and TheliaMain.sql does not create leaves a
 * new shop with a page that answers 500 (the notification center read agent_notification_ack, 0.4.5 to 0.5.0).
 */
final class TheliaMainSchemaTest extends TestCase
{
    public function testEveryTableOfTheSchemaIsCreatedByTheInstallScript(): void
    {
        $schema = new \DOMDocument();
        $schema->load(\dirname(__DIR__, 2).'/Config/schema.xml');
        $declared = [];
        foreach ($schema->getElementsByTagName('table') as $table) {
            $declared[] = $table->getAttribute('name');
        }

        $install = (string) file_get_contents(\dirname(__DIR__, 2).'/Config/TheliaMain.sql');
        preg_match_all('/^CREATE TABLE `(\w+)`/m', $install, $matches);

        self::assertNotEmpty($declared);
        self::assertSame([], array_values(array_diff($declared, $matches[1])), 'declared in schema.xml, not created by TheliaMain.sql');
        self::assertSame([], array_values(array_diff($matches[1], $declared)), 'created by TheliaMain.sql, not declared in schema.xml');
    }
}
