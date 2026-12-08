<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Unit tests for full-index reset and alias-safe deletion in engine::delete().
 *
 * @package    search_typesense
 * @category   test
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_typesense;

/**
 * Tests for fail-closed alias resolution and synonym preservation in engine::delete(null).
 *
 * @package    search_typesense
 * @category   test
 * @copyright  2026 Christopher Murad <chrismurad@mfgrpllc.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \search_typesense\engine
 */
final class engine_delete_test extends \advanced_testcase {
    /**
     * Build an engine instance wired to a custom stub client and collection name.
     *
     * @param client $stubclient Stub Typesense client.
     * @param string $collection Configured collection/alias name.
     * @return engine
     */
    protected function make_engine(client $stubclient, string $collection): engine {
        return new class ($stubclient, $collection) extends engine {
            /** @var client */
            private client $stubclient;

            /** @var string */
            private string $collname;

            /**
             * Constructor.
             *
             * @param client $stubclient Stub client.
             * @param string $collection Configured collection name.
             */
            public function __construct(client $stubclient, string $collection) {
                parent::__construct();
                $this->stubclient = $stubclient;
                $this->collname = $collection;
            }

            /**
             * Return the stub client.
             *
             * @return client
             */
            protected function get_client() {
                return $this->stubclient;
            }

            /**
             * Return the configured collection or alias name.
             *
             * @return string
             */
            protected function get_collection_name() {
                return $this->collname;
            }
        };
    }

    /**
     * Resolving an alias deletes the underlying physical collection, preserves synonym/curation sets, and re-upserts alias.
     *
     * @return void
     */
    public function test_delete_preserves_alias_and_synonym_curation_sets(): void {
        $this->resetAfterTest();
        set_config('stemming_reindex_needed', 1, 'search_typesense');

        $stub = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /** @var array[] Recorded API operations. */
            public array $ops = [];

            /**
             * Return alias mapping.
             *
             * @param string $name Alias name.
             * @return array|null
             */
            public function get_alias(string $name): ?array {
                $this->ops[] = ['op' => 'get_alias', 'name' => $name];
                return ['name' => $name, 'collection_name' => 'moodle_20261208010101'];
            }

            /**
             * Return physical collection metadata with synonym and curation sets.
             *
             * @param string $name Collection name.
             * @return array
             */
            public function get_collection(string $name): array {
                $this->ops[] = ['op' => 'get_collection', 'name' => $name];
                return [
                    'name' => $name,
                    'synonym_sets' => ['typesensepro_moodle'],
                    'curation_sets' => ['curated_top'],
                ];
            }

            /**
             * Record physical collection deletion.
             *
             * @param string $name Collection name.
             * @return void
             */
            public function delete_collection($name) {
                $this->ops[] = ['op' => 'delete_collection', 'name' => $name];
            }

            /**
             * Record collection recreation.
             *
             * @param string $name Collection name.
             * @param array $fields Schema fields.
             * @param string $defaultsortingfield Sort field.
             * @param array $extra Extra top-level properties.
             * @return array
             */
            public function create_collection($name, array $fields, $defaultsortingfield = 'modified', array $extra = []) {
                $this->ops[] = ['op' => 'create_collection', 'name' => $name, 'extra' => $extra];
                return ['name' => $name];
            }

            /**
             * Record alias re-upsert.
             *
             * @param string $name Alias name.
             * @param string $collectionname Target collection name.
             * @return array
             */
            public function upsert_alias(string $name, string $collectionname): array {
                $this->ops[] = ['op' => 'upsert_alias', 'name' => $name, 'target' => $collectionname];
                return ['name' => $name, 'collection_name' => $collectionname];
            }
        };

        $eng = $this->make_engine($stub, 'moodle_live');
        $eng->delete(null);

        $this->assertSame('delete_collection', $stub->ops[2]['op']);
        $this->assertSame('moodle_20261208010101', $stub->ops[2]['name']);
        $this->assertSame('create_collection', $stub->ops[3]['op']);
        $this->assertSame('moodle_20261208010101', $stub->ops[3]['name']);
        $this->assertSame(['typesensepro_moodle'], $stub->ops[3]['extra']['synonym_sets']);
        $this->assertSame(['curated_top'], $stub->ops[3]['extra']['curation_sets']);
        $this->assertSame('upsert_alias', $stub->ops[4]['op']);
        $this->assertSame('moodle_live', $stub->ops[4]['name']);
        $this->assertSame('moodle_20261208010101', $stub->ops[4]['target']);
        $this->assertFalse(get_config('search_typesense', 'stemming_reindex_needed'));
    }

    /**
     * Non-404 errors from get_alias() abort before any delete, create, or alias write executes.
     *
     * @return void
     */
    public function test_delete_aborts_when_alias_lookup_fails(): void {
        $this->resetAfterTest();

        $stub = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /** @var array[] Recorded destructive calls. */
            public array $writes = [];

            /**
             * Simulate HTTP 503 on alias lookup.
             *
             * @param string $name Alias name.
             * @return array|null
             */
            public function get_alias(string $name): ?array {
                throw new \moodle_exception('typesense:servererror', 'search_typesense', '', 'Service unavailable', 'HTTP 503');
            }

            /**
             * Track unexpected collection deletion.
             *
             * @param string $name Collection name.
             * @return void
             */
            public function delete_collection($name) {
                $this->writes[] = ['delete_collection', $name];
            }

            /**
             * Track unexpected collection creation.
             *
             * @param string $name Collection name.
             * @param array $fields Fields.
             * @param string $defaultsortingfield Sort field.
             * @param array $extra Extra properties.
             * @return array
             */
            public function create_collection($name, array $fields, $defaultsortingfield = 'modified', array $extra = []) {
                $this->writes[] = ['create_collection', $name];
                return [];
            }

            /**
             * Track unexpected alias write.
             *
             * @param string $name Alias name.
             * @param string $collectionname Target collection.
             * @return array
             */
            public function upsert_alias(string $name, string $collectionname): array {
                $this->writes[] = ['upsert_alias', $name, $collectionname];
                return [];
            }
        };

        $eng = $this->make_engine($stub, 'moodle_live');
        $thrown = false;
        try {
            $eng->delete(null);
        } catch (\moodle_exception $e) {
            $thrown = true;
            $this->assertSame('HTTP 503', $e->debuginfo);
        }
        $this->assertTrue($thrown);
        $this->assertSame([], $stub->writes);
    }

    /**
     * Malformed successful alias responses abort before the engine can treat the configured name as physical.
     *
     * @return void
     */
    public function test_delete_aborts_when_alias_response_is_malformed(): void {
        $this->resetAfterTest();

        $stub = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /**
             * Return an invalid JSON body with a successful HTTP status.
             *
             * @param string $method HTTP method.
             * @param string $path Request path.
             * @param mixed $body Request body.
             * @param array $query Query parameters.
             * @param int|null $timeout Request timeout.
             * @return array
             */
            protected function request_raw(
                string $method,
                string $path,
                $body = null,
                array $query = [],
                ?int $timeout = null
            ): array {
                return ['http_code' => 200, 'body' => 'not-json', 'error' => '', 'latency_ms' => 0.0];
            }
        };

        $eng = $this->make_engine($stub, 'moodle_live');
        try {
            $eng->delete(null);
            $this->fail('Malformed alias response should abort full-index deletion.');
        } catch (\moodle_exception $e) {
            $this->assertSame('HTTP 200', $e->debuginfo);
        }
    }

    /**
     * Malformed collection and alias listings throw instead of hiding possible name collisions.
     *
     * @return void
     */
    public function test_alias_and_collection_lists_reject_malformed_responses(): void {
        $this->resetAfterTest();
        $stub = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /** @var string */
            public string $response = '';

            /**
             * Return a canned successful response.
             *
             * @param string $method HTTP method.
             * @param string $path Request path.
             * @param mixed $body Request body.
             * @param array $query Query parameters.
             * @return string
             */
            protected function request($method, $path, $body = null, array $query = []) {
                return $this->response;
            }
        };

        $stub->response = '{"aliases":[{"name":"existing_alias"}]}';
        try {
            $stub->list_aliases();
            $this->fail('Alias lists with missing targets must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('Invalid alias', $e->debuginfo);
        }

        $stub->response = 'not-json';
        try {
            $stub->list_collections();
            $this->fail('Malformed collection lists must be rejected.');
        } catch (\moodle_exception $e) {
            $this->assertStringContainsString('Invalid collection', $e->debuginfo);
        }
    }

    /**
     * Non-404 errors from get_collection() abort before delete so synonym sets are never silently dropped.
     *
     * @return void
     */
    public function test_delete_aborts_when_collection_lookup_fails(): void {
        $this->resetAfterTest();

        $stub = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /** @var array[] Recorded destructive calls. */
            public array $writes = [];

            /**
             * Return valid alias mapping.
             *
             * @param string $name Alias name.
             * @return array|null
             */
            public function get_alias(string $name): ?array {
                return ['name' => $name, 'collection_name' => 'moodle_20261208010101'];
            }

            /**
             * Simulate HTTP 500 inspecting the target physical collection.
             *
             * @param string $name Collection name.
             * @return array
             */
            public function get_collection(string $name): array {
                throw new \moodle_exception('typesense:servererror', 'search_typesense', '', 'Internal error', 'HTTP 500');
            }

            /**
             * Track unexpected collection deletion.
             *
             * @param string $name Collection name.
             * @return void
             */
            public function delete_collection($name) {
                $this->writes[] = ['delete_collection', $name];
            }

            /**
             * Track unexpected collection creation.
             *
             * @param string $name Collection name.
             * @param array $fields Fields.
             * @param string $defaultsortingfield Sort field.
             * @param array $extra Extra properties.
             * @return array
             */
            public function create_collection($name, array $fields, $defaultsortingfield = 'modified', array $extra = []) {
                $this->writes[] = ['create_collection', $name];
                return [];
            }

            /**
             * Track unexpected alias write.
             *
             * @param string $name Alias name.
             * @param string $collectionname Target collection.
             * @return array
             */
            public function upsert_alias(string $name, string $collectionname): array {
                $this->writes[] = ['upsert_alias', $name, $collectionname];
                return [];
            }
        };

        $eng = $this->make_engine($stub, 'moodle_live');
        $thrown = false;
        try {
            $eng->delete(null);
        } catch (\moodle_exception $e) {
            $thrown = true;
            $this->assertSame('HTTP 500', $e->debuginfo);
        }
        $this->assertTrue($thrown);
        $this->assertSame([], $stub->writes);
    }

    /**
     * Missing collection (404 on alias and collection lookup) skips delete_collection and creates cleanly.
     *
     * @return void
     */
    public function test_delete_creates_fresh_when_alias_and_collection_return_404(): void {
        $this->resetAfterTest();

        $stub = new class ('typesense.test', 8108, 'http', 'test-key', true) extends client {
            /** @var array[] Recorded operations. */
            public array $ops = [];

            /**
             * Return null (HTTP 404).
             *
             * @param string $name Alias name.
             * @return array|null
             */
            public function get_alias(string $name): ?array {
                $this->ops[] = ['op' => 'get_alias', 'name' => $name];
                return null;
            }

            /**
             * Simulate HTTP 404 on physical collection lookup.
             *
             * @param string $name Collection name.
             * @return array
             */
            public function get_collection(string $name): array {
                throw new \moodle_exception('typesense:servererror', 'search_typesense', '', 'Not found', 'HTTP 404');
            }

            /**
             * Record unexpected deletion.
             *
             * @param string $name Collection name.
             * @return void
             */
            public function delete_collection($name) {
                $this->ops[] = ['op' => 'delete_collection', 'name' => $name];
            }

            /**
             * Record collection creation.
             *
             * @param string $name Collection name.
             * @param array $fields Fields.
             * @param string $defaultsortingfield Sort field.
             * @param array $extra Extra properties.
             * @return array
             */
            public function create_collection($name, array $fields, $defaultsortingfield = 'modified', array $extra = []) {
                $this->ops[] = ['op' => 'create_collection', 'name' => $name, 'extra' => $extra];
                return ['name' => $name];
            }

            /**
             * Record unexpected alias upsert.
             *
             * @param string $name Alias name.
             * @param string $collectionname Target collection.
             * @return array
             */
            public function upsert_alias(string $name, string $collectionname): array {
                $this->ops[] = ['op' => 'upsert_alias', 'name' => $name];
                return [];
            }
        };

        $eng = $this->make_engine($stub, 'moodle');
        $eng->delete(null);

        $opnames = array_column($stub->ops, 'op');
        $this->assertSame(['get_alias', 'create_collection'], $opnames);
        $this->assertSame('moodle', $stub->ops[1]['name']);
        $this->assertSame([], $stub->ops[1]['extra']);
    }
}
