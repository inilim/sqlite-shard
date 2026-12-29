<?php

declare(strict_types=1);

namespace Inilim\Test\Registry;

use Inilim\IPDO\IPDOSQLite;
use Inilim\SqliteShard\CreateConfig;
use Inilim\SqliteShard\Registry;
use Inilim\SqliteShard\Shard;
use Inilim\SqliteShard\Exception\ShardNotFreeException;
use Inilim\Test\TestCase;

/**
 * {@see Registry::withRent()}
 *
 *  «withRent»
 *
 * @internal
 */
final class WithRentTest extends TestCase
{
    // При наличии свободного шарда withRent арендует ровно один шард,
    // передаёт в callback Shard и Registry, возвращает результат callback
    // и освобождает шард после завершения callback.
    public function testRentsShardCallsCallbackWithShardAndRegistryAndReturnsResult(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 5,
        )));
        $freeBefore = \array_map(static fn(Shard $shard): string => $shard->id, $reg->getFreeShards());
        self::assertCount(5, $freeBefore);

        $seenShard = null;
        $seenRegistry = null;
        $seenArgsCount = -1;
        $inside = [];

        $result = $reg->withRent(static function (Shard $shard, Registry $registry) use (&$seenShard, &$seenRegistry, &$seenArgsCount, &$inside): array {
            $seenShard = $shard;
            $seenRegistry = $registry;
            $seenArgsCount = \func_num_args();
            $inside = [
                'valid' => $registry->rentValid($shard),
                'free' => $registry->isFree($shard),
                'free_count' => \count($registry->getFreeShards()),
            ];
            return ['answer' => 42, 'id' => $shard->id];
        });

        self::assertInstanceOf(Shard::class, $seenShard);
        self::assertSame($reg, $seenRegistry);
        self::assertSame($reg, $seenShard->reg);
        self::assertSame(2, $seenArgsCount);
        self::assertSame(['answer' => 42, 'id' => $seenShard->id], $result);
        self::assertSame(['valid' => true, 'free' => false, 'free_count' => 4], $inside);
        self::assertContains($seenShard->id, $freeBefore);
        self::assertTrue($reg->isFree($seenShard));
        self::assertFalse($reg->rentValid($seenShard));
        self::assertSame(-1, $reg->leftTimeUntilRelease($seenShard));
        self::assertCount(5, $reg->getFreeShards());
    }

    // Пользовательские аргументы передаются в callback после Shard и Registry
    // в том же порядке и с теми же типами и идентичностью объектов.
    public function testPassesUserArgumentsAfterShardAndRegistry(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 5,
        )));
        $object = new \stdClass();
        $object->name = 'ctx';

        $received = [];
        $callbackShard = null;
        $callbackRegistry = null;

        $result = $reg->withRent(static function (Shard $shard, Registry $registry, mixed ...$args) use (&$received, &$callbackShard, &$callbackRegistry): string {
            $callbackShard = $shard;
            $callbackRegistry = $registry;
            $received = $args;
            return 'completed';
        }, 42, 'text', ['k' => 'v'], $object, null, false);

        self::assertSame('completed', $result);
        self::assertInstanceOf(Shard::class, $callbackShard);
        self::assertSame($reg, $callbackRegistry);
        self::assertCount(6, $received);
        self::assertSame(42, $received[0]);
        self::assertSame('text', $received[1]);
        self::assertSame(['k' => 'v'], $received[2]);
        self::assertSame($object, $received[3]);
        self::assertNull($received[4]);
        self::assertFalse($received[5]);
        self::assertCount(5, $reg->getFreeShards());
    }

    // Результат callback возвращается без преобразований, включая null, false,
    // 0, пустую строку и пустой массив; после каждого вызова шард освобождён.
    public function testReturnsCallbackResultExactlyForFalsyAndEmptyValues(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 5,
        )));

        foreach ([null, false, 0, '', []] as $expected) {
            $actual = $reg->withRent(static fn(Shard $shard, Registry $registry) => $expected);
            self::assertSame($expected, $actual);
            self::assertCount(5, $reg->getFreeShards());
        }
    }

    // Если callback возвращает полученный Shard, withRent возвращает тот же
    // объект, но после возврата из метода этот объект уже освобождён.
    public function testReturnedShardObjectIsReleasedAfterMethodReturns(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 1,
        )));
        $seenShard = null;

        $returned = $reg->withRent(static function (Shard $shard, Registry $registry) use (&$seenShard): Shard {
            $seenShard = $shard;
            return $shard;
        });

        self::assertSame($seenShard, $returned);
        self::assertInstanceOf(Shard::class, $returned);
        self::assertTrue($reg->isFree($returned));
        self::assertFalse($reg->rentValid($returned));
        self::assertSame(-1, $reg->leftTimeUntilRelease($returned));
        self::assertCount(1, $reg->getFreeShards());
    }

    // Если все шарды заняты, withRent выбрасывает ShardNotFreeException
    // с сообщением 'There are no free shards', callback не вызывается,
    // аренда существующих шардов не меняется.
    public function testThrowsShardNotFreeExceptionWhenAllShardsBusyAndDoesNotInvokeCallback(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 2,
        )));
        $shards = $reg->getAllShards();
        foreach ($shards as $shard) {
            $reg->rent($shard);
        }

        $called = false;
        try {
            $reg->withRent(static function () use (&$called): void {
                $called = true;
            });
            self::fail('ShardNotFreeException expected');
        } catch (ShardNotFreeException $e) {
            self::assertSame('There are no free shards', $e->getMessage());
        }

        self::assertFalse($called);
        self::assertSame(2, $reg->getCountShards());
        self::assertCount(0, $reg->getFreeShards());
        foreach ($shards as $shard) {
            self::assertTrue($reg->rentValid($shard));
        }
    }

    // Для пустого реестра (все записи shards удалены) withRent также
    // выбрасывает ShardNotFreeException с сообщением 'There are no free shards'
    // и не вызывает callback.
    public function testThrowsShardNotFreeExceptionForEmptyRegistryAndDoesNotInvokeCallback(): void
    {
        $cfg = new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'empty',
            minShards: 1,
        );
        $reg = $this->registerRegistry(Registry::create($cfg));
        $ipdo = new IPDOSQLite($cfg->ptfRegistry);
        try {
            $ipdo->exec('DELETE FROM shards');
        } finally {
            $ipdo->close();
        }
        self::assertSame(0, $reg->getCountShards());

        $called = false;
        try {
            $reg->withRent(static function () use (&$called): void {
                $called = true;
            });
            self::fail('ShardNotFreeException expected');
        } catch (ShardNotFreeException $e) {
            self::assertSame('There are no free shards', $e->getMessage());
        }

        self::assertFalse($called);
        self::assertCount(0, $reg->getFreeShards());
    }

    // Исключение из callback пробрасывается тем же экземпляром, а шард
    // всё равно освобождается в finally и может быть арендован снова.
    public function testReleasesShardWhenCallbackThrowsException(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 1,
        )));
        $expected = new \RuntimeException('callback failed');
        $shardId = null;

        try {
            $reg->withRent(static function (Shard $shard) use (&$shardId, $expected): void {
                $shardId = $shard->id;
                throw $expected;
            });
            self::fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            self::assertSame($expected, $e);
        }

        self::assertIsString($shardId);
        $shard = null;
        foreach ($reg->getAllShards() as $candidate) {
            if ($candidate->id === $shardId) {
                $shard = $candidate;
                break;
            }
        }
        self::assertNotNull($shard);
        self::assertTrue($reg->isFree($shard));
        self::assertFalse($reg->rentValid($shard));
        self::assertCount(1, $reg->getFreeShards());

        $reg->rent($shard);
        self::assertTrue($reg->rentValid($shard));
    }

    // Ошибка (Error) из callback также не мешает освобождению шарда в finally.
    public function testReleasesShardWhenCallbackThrowsError(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 2,
        )));
        $expected = new \Error('callback error');

        try {
            $reg->withRent(static function () use ($expected): void {
                throw $expected;
            });
            self::fail('Error expected');
        } catch (\Error $e) {
            self::assertSame($expected, $e);
        }

        self::assertSame(2, $reg->getCountShards());
        self::assertCount(2, $reg->getFreeShards());
    }

    // Если callback сам освобождает шард, окончательное освобождение в withRent
    // не бросает исключение и не обновляет updated_at повторно.
    public function testCallbackCanReleaseShardManuallyAndFinalReleaseDoesNotChangeTimestamp(): void
    {
        $cfg = new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'manual',
            minShards: 1,
        );
        $reg = $this->registerRegistry(Registry::create($cfg));
        $shard = $reg->getAllShards()[0];

        $freeInside = null;
        $timestampAfterManualRelease = null;

        $result = $reg->withRent(static function (Shard $shard, Registry $registry) use ($cfg, &$freeInside, &$timestampAfterManualRelease): string {
            $shard->release();
            $freeInside = $registry->isFree($shard);

            $ipdo = new IPDOSQLite($cfg->ptfRegistry);
            try {
                $row = $ipdo->exec(
                    'SELECT updated_at FROM shards WHERE id = {id}',
                    ['id' => $shard->id],
                    IPDOSQLite::FETCH_ONCE_NUM
                );
                $timestampAfterManualRelease = (int)$row[0];
            } finally {
                $ipdo->close();
            }

            return 'manual-release';
        });

        self::assertSame('manual-release', $result);
        self::assertTrue($freeInside);
        self::assertTrue($reg->isFree($shard));
        self::assertIsInt($timestampAfterManualRelease);

        $ipdo = new IPDOSQLite($cfg->ptfRegistry);
        try {
            $row = $ipdo->exec(
                'SELECT updated_at FROM shards WHERE id = {id}',
                ['id' => $shard->id],
                IPDOSQLite::FETCH_ONCE_NUM
            );
            $timestampAfterFinalRelease = (int)$row[0];
        } finally {
            $ipdo->close();
        }

        self::assertSame($timestampAfterManualRelease, $timestampAfterFinalRelease);
    }

    // Если callback освободил шард вручную и затем выбросил исключение,
    // исходное исключение пробрасывается, а шард остаётся свободным.
    public function testCallbackThrowsAfterManualReleasePreservesExceptionAndShardIsFree(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 1,
        )));
        $expected = new \LogicException('after release');

        try {
            $reg->withRent(static function (Shard $shard) use ($expected): void {
                $shard->release();
                throw $expected;
            });
            self::fail('LogicException expected');
        } catch (\LogicException $e) {
            self::assertSame($expected, $e);
        }

        self::assertCount(1, $reg->getFreeShards());
    }

    // Вложенный withRent арендует другой шард; внешний шард остаётся
    // валидным и занятым внутри внутреннего callback, после завершения
    // обоих вызовов свободны оба шарда.
    public function testNestedWithRentUsesAnotherShardAndKeepsOuterLeaseValid(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 2,
        )));

        $outerId = null;
        $innerId = null;
        $outerValidInsideInner = null;
        $outerFreeInsideInner = null;
        $innerValid = null;

        $result = $reg->withRent(static function (Shard $outerShard, Registry $registry) use (&$outerId, &$innerId, &$outerValidInsideInner, &$outerFreeInsideInner, &$innerValid): string {
            $outerId = $outerShard->id;

            $innerResult = $registry->withRent(static function (Shard $innerShard, Registry $innerRegistry) use (&$innerId, &$innerValid, &$outerValidInsideInner, &$outerFreeInsideInner, $outerShard, $registry): string {
                $innerId = $innerShard->id;
                $innerValid = $innerRegistry->rentValid($innerShard);
                $outerValidInsideInner = $registry->rentValid($outerShard);
                $outerFreeInsideInner = $registry->isFree($outerShard);

                return 'inner';
            });

            return 'outer:' . $innerResult;
        });

        self::assertSame('outer:inner', $result);
        self::assertIsString($outerId);
        self::assertIsString($innerId);
        self::assertNotSame($outerId, $innerId);
        self::assertTrue($innerValid);
        self::assertTrue($outerValidInsideInner);
        self::assertFalse($outerFreeInsideInner);
        self::assertCount(2, $reg->getFreeShards());
    }

    // Заранее арендованный шард не затрагивается: withRent арендует второй,
    // внутри callback заранее арендованный остаётся занятым, а после вызова
    // он по-прежнему занят; использованный withRent шард свободен.
    public function testWithRentDoesNotTouchOtherBusyShards(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 2,
        )));
        $shards = $reg->getAllShards();
        $busy = $shards[0];
        $reg->rent($busy);

        $usedId = null;
        $busyValidInside = null;
        $busyFreeInside = null;

        $result = $reg->withRent(static function (Shard $shard, Registry $registry) use (&$usedId, &$busyValidInside, &$busyFreeInside, $busy): string {
            $usedId = $shard->id;
            $busyValidInside = $registry->rentValid($busy);
            $busyFreeInside = $registry->isFree($busy);

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertIsString($usedId);
        self::assertNotSame($busy->id, $usedId);
        self::assertTrue($busyValidInside);
        self::assertFalse($busyFreeInside);
        self::assertTrue($reg->rentValid($busy));
        self::assertFalse($reg->isFree($busy));

        $usedShard = null;
        foreach ($reg->getAllShards() as $candidate) {
            if ($candidate->id === $usedId) {
                $usedShard = $candidate;
                break;
            }
        }
        self::assertNotNull($usedShard);
        self::assertTrue($reg->isFree($usedShard));
        self::assertCount(1, $reg->getFreeShards());
    }

    // Просроченный активный шард может быть арендован через withRent;
    // внутри callback аренда валидна, после вызова шард свободен.
    public function testRentsExpiredActiveShardAndReleasesIt(): void
    {
        $cfg = new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'expired',
            minShards: 1,
            rentTimeout: 30,
        );
        $reg = $this->registerRegistry(Registry::create($cfg));
        $shard = $reg->getAllShards()[0];
        $reg->rent($shard);

        $ipdo = new IPDOSQLite($cfg->ptfRegistry);
        try {
            $ipdo->exec(
                'UPDATE shards SET updated_at = {t} WHERE id = {id}',
                ['t' => \time() - 40, 'id' => $shard->id]
            );
        } finally {
            $ipdo->close();
        }
        self::assertTrue($reg->isFree($shard));

        $usedId = null;
        $validInside = null;

        $result = $reg->withRent(static function (Shard $shard, Registry $registry) use (&$usedId, &$validInside): string {
            $usedId = $shard->id;
            $validInside = $registry->rentValid($shard);

            return 'expired';
        });

        self::assertSame('expired', $result);
        self::assertSame($shard->id, $usedId);
        self::assertTrue($validInside);
        self::assertTrue($reg->isFree($shard));
        self::assertFalse($reg->rentValid($shard));
        self::assertCount(1, $reg->getFreeShards());
    }

    // Внутри callback шард полностью работоспособен: через getIPDO()
    // выполняется INSERT, а после освобождения запись сохраняется на диске.
    public function testShardIsUsableInsideCallbackAndWritesPersistAfterRelease(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 1,
        )));

        $shardId = null;
        $countInside = null;

        $result = $reg->withRent(static function (Shard $shard, Registry $registry) use (&$shardId, &$countInside): int {
            $shardId = $shard->id;
            $ipdo = $shard->getIPDO();
            try {
                $ipdo->exec("INSERT INTO items (name) VALUES ('withRent')", [], IPDOSQLite::FETCH_VOID);
                $row = $ipdo->exec(
                    "SELECT COUNT(*) FROM items WHERE name = 'withRent'",
                    [],
                    IPDOSQLite::FETCH_ONCE_NUM
                );
                $countInside = (int)$row[0];
            } finally {
                $ipdo->close();
            }

            return $countInside;
        });

        self::assertSame(1, $result);
        self::assertSame(1, $countInside);
        self::assertIsString($shardId);

        $shard = null;
        foreach ($reg->getAllShards() as $candidate) {
            if ($candidate->id === $shardId) {
                $shard = $candidate;
                break;
            }
        }
        self::assertNotNull($shard);
        self::assertTrue($reg->isFree($shard));

        $ipdo = $reg->getIPDOByShard($shard);
        try {
            $row = $ipdo->exec(
                "SELECT COUNT(*) FROM items WHERE name = 'withRent'",
                [],
                IPDOSQLite::FETCH_ONCE_NUM
            );
            self::assertSame(1, (int)$row[0]);
        } finally {
            $ipdo->close();
        }
    }

    // Внутри callback успешно выполняется heartbeat, аренда остаётся
    // валидной, остаток времени соответствует rent_timeout; после вызова
    // шард свободен.
    public function testHeartbeatWorksInsideCallbackAndShardIsReleasedAfter(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 1,
        )));
        $left = null;

        $result = $reg->withRent(static function (Shard $shard, Registry $registry) use (&$left): bool {
            $registry->heartbeat($shard);
            $left = $registry->leftTimeUntilRelease($shard);

            return $registry->rentValid($shard);
        });

        self::assertTrue($result);
        self::assertIsInt($left);
        self::assertGreaterThanOrEqual(28, $left);
        self::assertLessThanOrEqual(30, $left);
        self::assertCount(1, $reg->getFreeShards());
    }

    // withRent не создаёт и не удаляет шарды и sqlite-файлы; после вызова
    // количество шардов и свободных шардов совпадает с исходным.
    public function testDoesNotCreateShardsOrFilesAndRestoresFreeCount(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 3,
        )));

        $filesBefore = \glob($this->tmpDir . '/*.sqlite') ?: [];
        \sort($filesBefore);

        $result = $reg->withRent(static fn(Shard $shard, Registry $registry): string => 'done');

        self::assertSame('done', $result);
        self::assertSame(3, $reg->getCountShards());
        self::assertCount(3, $reg->getFreeShards());

        $filesAfter = \glob($this->tmpDir . '/*.sqlite') ?: [];
        \sort($filesAfter);
        self::assertSame($filesBefore, $filesAfter);
    }

    // Передача не-callable значения при strict_types=1 выбрасывает TypeError
    // до аренды шарда; набор свободных шардов не меняется.
    public function testNonCallableCallbackThrowsTypeErrorBeforeRenting(): void
    {
        $reg = $this->registerRegistry(Registry::create(new CreateConfig(
            baseDir: $this->tmpDir,
            schemaSql: ['CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)'],
            name: 'test',
            minShards: 2,
        )));

        $freeBefore = \array_map(static fn(Shard $shard): string => $shard->id, $reg->getFreeShards());
        self::assertCount(2, $freeBefore);

        foreach (['__definitely_not_callable__', 123, null, []] as $bad) {
            try {
                $reg->withRent($bad);
                self::fail('TypeError expected for ' . \get_debug_type($bad));
            } catch (\TypeError) {
            }
        }

        $freeAfter = \array_map(static fn(Shard $shard): string => $shard->id, $reg->getFreeShards());
        \sort($freeBefore);
        \sort($freeAfter);
        self::assertSame($freeBefore, $freeAfter);
        self::assertCount(2, $reg->getFreeShards());
    }
}
