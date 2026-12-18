<?php

declare(strict_types=1);

namespace Nitromethane\Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Eloquent under concurrent requests: models created in transactions, relations loaded lazily after a wait, model
 * events and global scopes that read the request's signed-in user.
 */
final class EloquentTest extends FeatureTestCase
{
    private ?string $sqlite = null;

    protected function tearDown(): void
    {
        if ($this->sqlite !== null) {
            @unlink($this->sqlite);
        }

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function connections(): iterable
    {
        yield 'sqlite' => ['sqlite'];
        yield 'mysql' => ['mysql'];
    }

    #[DataProvider('connections')]
    public function test_each_request_works_with_its_own_models_user_and_transaction(string $connection): void
    {
        $this->useConnection($connection);

        $responses = $this->json([
            'alpha' => self::request('/eloquent/alpha?sleep=0.08', ['X-User' => '1']),
            'beta' => self::request('/eloquent/beta?sleep=0.02', ['X-User' => '2']),
            'gamma' => self::request('/eloquent/gamma?sleep=0.05', ['X-User' => '3']),
        ]);

        foreach (['alpha' => 1, 'beta' => 2, 'gamma' => 3] as $title => $user) {
            self::assertSame($user, $responses[$title]['user']);
            self::assertSame($user, $responses[$title]['post_user']);
            self::assertSame(["first on {$title}", "second on {$title}"], $responses[$title]['comments']);
            self::assertSame([$title], $responses[$title]['visible_titles']);
        }
    }

    private function useConnection(string $connection): void
    {
        $config = $this->requests->worker->app['config'];

        if ($connection === 'mysql' && getenv('NITRO_TEST_MYSQL') !== '1') {
            self::markTestSkipped('Set NITRO_TEST_MYSQL=1 with a MySQL server at DB_HOST.');
        }

        if ($connection === 'sqlite') {
            $this->sqlite = sys_get_temp_dir() . '/nitro-eloquent-' . getmypid() . '.sqlite';
            touch($this->sqlite);
            $config->set('database.connections.sqlite.database', $this->sqlite);
        }

        $config->set('database.default', $connection);
        $schema = $this->requests->worker->app['db']->connection($connection)->getSchemaBuilder();
        $schema->dropIfExists('comments');
        $schema->dropIfExists('posts');
        $schema->create('posts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('title');
            $table->timestamps();
        });
        $schema->create('comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_id');
            $table->string('body');
            $table->timestamps();
        });
    }
}
