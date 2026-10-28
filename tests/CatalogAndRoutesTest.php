<?php
declare(strict_types=1);

namespace Tests;

use M2\Api;
use M2\Catalog;
use M2\Users;
use PHPUnit\Framework\TestCase;

final class CatalogAndRoutesTest extends TestCase
{
    public function testCatalogValidateSchemaAndRemoteCmdsStripping(): void
    {
        $doc = [
            'schema' => Catalog::SCHEMA,
            'version' => '1.0',
            'name' => 'Test Catalog',
            'security' => [
                'categories' => ['firewall' => 'Firewall'],
                'tools' => [
                    [
                        'key' => 'testtool',
                        'name' => 'Test Tool',
                        'cat' => 'firewall',
                        'kind' => 'pkg',
                        'origin' => 'security/testtool',
                        'cmds' => [
                            ['Start', '/usr/local/bin/testtool start'],
                        ],
                    ],
                ],
            ],
        ];

        // Local validation preserves cmds
        [$localData, $localSkipped] = Catalog::validate($doc, false);
        $this->assertSame(0, $localSkipped);
        $this->assertCount(1, $localData['security']['tools']['testtool']['cmds']);

        // Remote validation strips all cmds
        [$remoteData, $remoteSkipped] = Catalog::validate($doc, true);
        $this->assertSame(0, $remoteSkipped);
        $this->assertCount(0, $remoteData['security']['tools']['testtool']['cmds']);
    }

    public function testRoutePermissionsAreValidInRoles(): void
    {
        $allRolesPerms = Users::allPermissions();
        $routes = Api::routes();

        $this->assertNotEmpty($routes);

        foreach ($routes as $routeKey => $def) {
            if (isset($def['perm'])) {
                $perm = $def['perm'];
                $this->assertTrue(
                    in_array($perm, $allRolesPerms, true),
                    "Route '$routeKey' has unknown permission '$perm' not defined in any user role."
                );
            }
        }
    }

    public function testNoStateChangingGetRoutes(): void
    {
        $routes = Api::routes();
        $stateChangingPatterns = [
            'create', 'delete', 'remove', 'save', 'update', 'start', 'stop', 'restart', 'tick', 'kill', 'clear', 'clean'
        ];

        foreach (array_keys($routes) as $routeKey) {
            [$method, $path] = explode(' ', $routeKey, 2);
            if ($method === 'GET') {
                $segments = explode('/', strtolower($path));
                $lastSegment = end($segments);
                foreach ($stateChangingPatterns as $action) {
                    $this->assertNotSame(
                        $action,
                        $lastSegment,
                        "GET route '$routeKey' appears to be state-changing ($action). State modifications must use POST."
                    );
                }
            }
        }
    }
}
