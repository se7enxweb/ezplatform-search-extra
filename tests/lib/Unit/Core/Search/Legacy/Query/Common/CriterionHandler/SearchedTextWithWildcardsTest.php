<?php

declare(strict_types=1);

namespace Netgen\EzPlatformSearchExtra\Tests\Unit\Core\Search\Legacy\Query\Common\CriterionHandler;

use Doctrine\DBAL\DriverManager;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion;
use eZ\Publish\API\Repository\Values\Content\Query\Criterion\Operator;
use eZ\Publish\Core\Persistence\TransformationProcessor;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriteriaConverter;
use eZ\Publish\Core\Search\Legacy\Content\Common\Gateway\CriterionHandler;
use eZ\Publish\SPI\Persistence\Content\Language\Handler as LanguageHandler;
use Netgen\EzPlatformSearchExtra\API\Values\Content\Query\Criterion\ContentName as ContentNameCriterion;
use Netgen\EzPlatformSearchExtra\API\Values\Content\Query\Criterion\UserEmail as UserEmailCriterion;
use Netgen\EzPlatformSearchExtra\API\Values\Content\Query\Criterion\UserLogin as UserLoginCriterion;
use Netgen\EzPlatformSearchExtra\Core\Search\Legacy\Query\Common\CriterionHandler\ContentName;
use Netgen\EzPlatformSearchExtra\Core\Search\Legacy\Query\Common\CriterionHandler\UserEmail;
use Netgen\EzPlatformSearchExtra\Core\Search\Legacy\Query\Common\CriterionHandler\UserLogin;
use PHPUnit\Framework\TestCase;

/**
 * "%", "_" and a backslash in a searched text stand for themselves, only "*" is a wildcard.
 *
 * Runs on SQLite, which knows no escape character unless the condition names one.
 *
 * @internal
 */
final class SearchedTextWithWildcardsTest extends TestCase
{
    private const TEXTS = [
        1 => '100% cotton',
        2 => '100x cotton',
        3 => 'web_admin',
        4 => 'webxadmin',
        5 => 'c:\temp',
        6 => 'c:xtemp',
        7 => 'hello!',
        8 => 'hello',
    ];

    /** @var \Doctrine\DBAL\Connection */
    private $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE test_content (id INTEGER, initial_language_id INTEGER, language_mask INTEGER)'
        );
        $this->connection->executeStatement(
            'CREATE TABLE ezcontentobject_name (contentobject_id INTEGER, language_id INTEGER, name VARCHAR(255))'
        );
        $this->connection->executeStatement(
            'CREATE TABLE ezuser (contentobject_id INTEGER, login VARCHAR(150), email VARCHAR(150))'
        );
        foreach (self::TEXTS as $id => $text) {
            $this->connection->insert('test_content', ['id' => $id, 'initial_language_id' => 2, 'language_mask' => 2]);
            $this->connection->insert(
                'ezcontentobject_name',
                ['contentobject_id' => $id, 'language_id' => 2, 'name' => $text]
            );
            $this->connection->insert('ezuser', ['contentobject_id' => $id, 'login' => $text, 'email' => $text]);
        }
    }

    /**
     * @dataProvider provideSearchedTexts
     */
    public function testContentName(string $text, array $expectedIds): void
    {
        self::assertSame(
            $expectedIds,
            $this->find(
                new ContentName($this->connection, $this->createMock(LanguageHandler::class)),
                new ContentNameCriterion(Operator::LIKE, $text)
            )
        );
    }

    /**
     * @dataProvider provideSearchedTexts
     */
    public function testUserLogin(string $text, array $expectedIds): void
    {
        $processor = $this->createMock(TransformationProcessor::class);
        $processor->method('transformByGroup')->willReturnArgument(0);

        self::assertSame(
            $expectedIds,
            $this->find(
                new UserLogin($this->connection, $processor),
                new UserLoginCriterion(Operator::LIKE, $text)
            )
        );
    }

    /**
     * @dataProvider provideSearchedTexts
     */
    public function testUserEmail(string $text, array $expectedIds): void
    {
        self::assertSame(
            $expectedIds,
            $this->find(new UserEmail($this->connection), new UserEmailCriterion(Operator::LIKE, $text))
        );
    }

    public static function provideSearchedTexts(): iterable
    {
        yield 'percent sign' => ['100%*', [1]];
        yield 'underscore' => ['web_admin', [3]];
        yield 'backslash' => ['c:\*', [5]];
        yield 'the escape character' => ['*!', [7]];
        yield 'nothing to escape' => ['web*', [3, 4]];
    }

    private function find(CriterionHandler $handler, Criterion $criterion): array
    {
        $query = $this->connection->createQueryBuilder();
        $query->select('c.id')->from('test_content', 'c')->orderBy('c.id')->where(
            $handler->handle($this->createMock(CriteriaConverter::class), $query, $criterion, [])
        );

        return array_map(
            'intval',
            $this->connection->fetchFirstColumn(
                $query->getSQL(),
                $query->getParameters(),
                $query->getParameterTypes()
            )
        );
    }
}
