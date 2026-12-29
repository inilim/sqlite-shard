<?php

declare(strict_types=1);

namespace Inilim\SqliteShard;

use Inilim\IPDO\IPDOSQLite;
use Inilim\SqliteShard\CreateConfig;
use Inilim\SqliteShard\Exception\RegistryCreateException;
use Inilim\SqliteShard\Exception\SqliteShardException;
use Inilim\SqliteShard\Kv;
use Inilim\SqliteShard\Registry;
use Inilim\Tool\File;
use Inilim\Tool\FS;
use Inilim\Tool\ID;
use Inilim\Tool\Other;
use Inilim\Tool\Path;

/**
 * @internal
 */
class RegistryCreate
{
    function create(CreateConfig $config): Registry
    {
        $files = [];
        try {

            // INFO callback для очищения переменных, они не очищаются если выбросится исключение, тем самым файлы не удалятся
            [$ipdoReg, $kv] = (static function (CreateConfig $config, int $version, array &$files): array {
                $ptf = $config->ptfRegistry;
                if (FS::isFile($ptf)) {
                    throw new RegistryCreateException(\sprintf('File registry exists "%s"', $ptf));
                }
                $time = \time();
                File::put($ptf, '');
                $files[] = $ptf;
                $ipdoReg = \DIClass(IPDOSQLite::class, [$ptf]);
                foreach (
                    [
                        'CREATE TABLE kv (k TEXT PRIMARY KEY NOT NULL, v TEXT NOT NULL)',
                        'CREATE TABLE shards (id TEXT PRIMARY KEY NOT NULL, schema_version INTEGER NOT NULL, active INTEGER NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, owner_token TEXT)',
                    ] as $sql
                ) {
                    $ipdoReg->exec($sql);
                }

                $kv = \DIClass(Kv::class, [$ipdoReg]);
                foreach (
                    [
                        'registry_creation_completed' => false,
                        'version'      => $version,
                        'shards_creation_lock' => null,
                        'name'         => $config->name,
                        'schema_sql'   => $config->schemaSql,
                        'rent_timeout' => $config->rentTimeout,
                        'min_shards'   => $config->minShards,
                        'created_at'   => $time,
                    ] as $key => $value
                ) {
                    $kv->set($key, $value);
                }

                // INFO При больших количествах воркеров, производительность в реестр может упиратся.
                // TODO стоит сделать этот режим опциональным?
                $ipdoReg->setJournalMode('wal');

                return [$ipdoReg, $kv];
            })($config, Registry::VERSION, $files);

            /** @var IPDOSQLite $ipdoReg */
            /** @var Kv $kv */
            $files = [];

            $registry = (static function (IPDOSQLite $ipdoReg, Kv $kv): Registry {
                return new Registry(ipdo: $ipdoReg, kv: $kv);
            })
                ->bindTo(null, Registry::class)($ipdoReg, $kv);
            /** @var Registry $registry */
            $registry->createNewShards($config->minShards);

            // INFO Подтверждаем что реестр создан полноценно
            $kv->set('registry_creation_completed', true);

            return $registry;
        } catch (\Throwable $e) {
            if ([] !== $files) {
                FS::unlink_m2($files);
            }

            if ($e instanceof SqliteShardException) {
                throw $e;
            } else {
                throw new RegistryCreateException(\sprintf('[%s] : "%s"', $e->getMessage(), $e::class), previous: $e);
            }
        }
    }
}
