<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Admin\ExchangeFiles;
use App\Tests\Fixtures\PortalCase;

/** Operator input must target exactly the intended object, even if the request contains a typo. */
final class ManagementInputTest extends PortalCase
{
    public function testMalformedToolUpdateNeverChangesAnEntireService(): void
    {
        $owner = $this->signIn();
        $token = $this->accounts->key($owner, true);
        $this->service();
        $revision = $this->action('definitions.show')['revision'];
        $cases = [
            ['permissions.set', ['connection' => 'api', 'tool' => 'read', 'access' => 'deny']],
            ['permissions.set', ['connection' => 'api', 'name' => null, 'access' => 'permit']],
            ['permissions.set', ['connection' => 'api', 'prefix' => 'rp', 'access' => 'hold']],
            ['connections.save', ['definition' => ['type' => 'mcp', 'id' => 'new', 'discovery' => []]]],
            ['users.assign', ['id' => $owner->id, 'role' => 'admin', 'group' => ['readers']]],
            ['connections.delete', ['connection' => 'api', 'revision' => null]],
            ['discover', ['connection' => 'api', 'user' => $owner->id]],
            ['tools.list', ['user' => $owner->id]],
        ];
        foreach ($cases as [$action, $input]) {
            $this->client->jsonRequest('POST', self::ORIGIN . '/api/admin/' . $action, $input, [
                'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            ]);
            self::assertResponseStatusCodeSame(422);
            self::assertSame($revision, $this->action('definitions.show')['revision']);
        }
    }

    public function testInlineYamlAndStrictJsonAreDistinct(): void
    {
        $yaml = "{value: '{input.save}', equals: true}";
        self::assertEquals((object) ['value' => '{input.save}', 'equals' => true], ExchangeFiles::decode($yaml));
        $this->expectException(\DomainException::class);
        ExchangeFiles::decode($yaml, true);
    }

    public function testSubdirectoryCannotPublishIntoTheDocumentRoot(): void
    {
        $files = new ExchangeFiles($this->root, $this->root);
        $this->expectExceptionMessage('sync_failed');
        $files->path(['ASTERISM_EXPORT_DIR' => 'public/config', 'ASTERISM_EXPORT_FORMAT' => 'json']);
    }

    public function testWorkflowComparisonValuesKeepFloatingPointTypesAcrossInterfaces(): void
    {
        $owner = $this->signIn();
        $token = $this->accounts->key($owner, true);
        $this->service();
        $this->action('tools.save', ['definition' => (object) [
            'name' => 'compare', 'prefix' => 'wk', 'description' => 'Compare a measured value',
            'steps' => [
                (object) ['id' => 'first', 'tool' => 'rp_read'],
                (object) ['id' => 'second', 'tool' => 'rp_read',
                    'when' => (object) ['value' => '{first.result}', 'equals' => 1.0]],
            ],
        ]]);
        $edit = $this->get('/admin/workflows?edit=wk_compare');
        $text = $edit->filterXPath('//textarea[@name="steps[1][when]"]')->text();
        self::assertSame(1.0, json_decode($text, flags: JSON_THROW_ON_ERROR)->equals);
        $this->client->request('POST', self::ORIGIN . '/api/admin/definitions.show', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], content: '{}');
        self::assertResponseIsSuccessful();
        $response = json_decode($this->client->getResponse()->getContent(), flags: JSON_THROW_ON_ERROR);
        self::assertSame(1.0, $response->definition->tools[0]->steps[1]->when->equals);
    }
}
