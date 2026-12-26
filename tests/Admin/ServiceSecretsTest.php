<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Configuration\ConfigLoader;
use App\Credentials\ServiceSecrets;
use App\Tests\Fixtures\PortalCase;

/** Managed service credentials never travel in the shared definition document. */
final class ServiceSecretsTest extends PortalCase
{
    public function testServerChangesCannotMoveSecrets(): void
    {
        $this->signIn();
        $this->action('settings.update', ['ASTERISM_AUTO_EXPORT' => '1', 'ASTERISM_EXPORT_DIR' => '.']);
        $fields = [
            'id' => 'demo', 'type' => 'mcp', 'name' => 'Demo', 'prefix' => 'dem',
            'server' => 'https://service.example.org/mcp', 'authentication' => 'bearer',
            'action' => 'connections.save', 'credential' => 'private-service-value',
            'revision' => $this->action('definitions.show')['revision'],
        ];
        $this->post('/admin/connections?edit=', $fields);
        self::assertResponseRedirects('/admin/connections', 303);
        $loader = self::getContainer()->get(ConfigLoader::class);
        $export = file_get_contents($this->root . '/asterism.yaml');
        $reference = ServiceSecrets::reference('demo');
        self::assertStringContainsString($reference, $export);
        self::assertStringNotContainsString($fields['credential'], $export);
        self::assertStringNotContainsString($fields['credential'], $this->get('/admin/connections?edit=demo')->html());
        self::assertSame($fields['credential'], $loader->load()->connections['demo']->credential);
        $node = $this->action('definitions.show')['definition']->connections[0];
        $node->server = 'https://different.example.org/mcp';
        try {
            $this->action('connections.save', ['definition' => $node]);
            self::fail('The credential followed the destination.');
        } catch (\DomainException $error) {
            self::assertSame('invalid_definition', $error->getMessage());
        }
        self::assertSame($fields['server'], $loader->load()->connections['demo']->server);
        $name = substr($reference, 5, -2);
        $_ENV[$name] = 'environment-value';
        try {
            self::assertSame('environment-value', $loader->load()->connections['demo']->credential);
            $page = $this->get('/admin/connections?edit=demo');
            self::assertCount(1, $page->filterXPath('//input[@name="credential" and @disabled]'));
            $this->action('connections.save', ['definition' => $node, 'credential' => 'ignored']);
            self::fail('A locked credential was overwritten.');
        } catch (\DomainException $error) {
            self::assertSame('locked_setting', $error->getMessage());
        } finally {
            unset($_ENV[$name]);
        }
        $this->action('connections.save', ['definition' => $node, 'credential' => 'fresh-value']);
        self::assertSame('fresh-value', $loader->load()->connections['demo']->credential);
        $this->action('connections.delete', ['connection' => 'demo']);
        $this->expectExceptionMessage('invalid_definition');
        $this->action('connections.save', ['definition' => $node]);
    }
}
