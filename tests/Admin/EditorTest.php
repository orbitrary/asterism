<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Access\Decision;
use App\Access\Policy;
use App\Access\Principal;
use App\Catalog\DiscoveryOptions;
use App\Tests\Fixtures\PortalCase;

/** Exercise the editor's failure paths with real CSRF tokens and stored definitions. */
final class EditorTest extends PortalCase
{
    public function testInvalidUploadFormPreservesOnlyNonSecretFields(): void
    {
        $this->signIn();
        $revision = $this->action('definitions.show')['revision'];
        $page = $this->post('/admin/connections?edit=', [
            'action' => 'connections.save', 'type' => 'openapi', 'server' => 'https://reports.example.org',
            'id' => 'reports', 'name' => 'Reports & data', 'prefix' => 'rp', 'scope' => 'shared',
            'authentication' => 'bearer', 'credential' => 'synthetic-credential', 'discovery' => '{',
            'revision' => $revision,
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('Reports & data', $page->filterXPath('//input[@name="name"]')->attr('value'));
        self::assertSame('openapi', $page->filterXPath('//select[@name="type"]/option[@selected]')->attr('value'));
        self::assertSame('{', $page->filterXPath('//textarea[@name="discovery"]')->text());
        self::assertNull($page->filterXPath('//input[@name="id"]')->attr('readonly'));
        self::assertStringNotContainsString('synthetic-credential', $this->client->getResponse()->getContent());
        self::assertSame($revision, $this->action('definitions.show')['revision']);
    }

    public function testFailedWorkflowKeepsRawStepsAndEscapesUserInput(): void
    {
        $this->signIn();
        $this->service();
        $page = $this->post('/admin/workflows?edit=', [
            'action' => 'tools.save', 'kind' => 'workflow', 'name' => 'weekly', 'description' => 'Week report',
            'prefix' => 'wk', 'steps' => [
                ['id' => 'first', 'tool' => 'rp_read'],
                ['id' => 'second', 'tool' => 'rp_read', 'arguments' => '{"key": </textarea><script>'],
            ],
            'revision' => $this->action('definitions.show')['revision'],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('weekly', $page->filterXPath('//input[@name="name"]')->attr('value'));
        self::assertSame('{"key": </textarea><script>', $page->filterXPath(
            '//textarea[@name="steps[1][arguments]"]'
        )->text());
        self::assertStringNotContainsString('</textarea><script>', $this->client->getResponse()->getContent());
    }

    public function testCreateCannotOverwriteAnExistingToolAndEditPreservesFallback(): void
    {
        $this->signIn();
        $this->service();
        $fields = [
            'action' => 'tools.save', 'kind' => 'http', 'name' => 'read', 'description' => 'Another description',
            'connection' => 'api', 'access' => 'permit', 'method' => 'GET', 'path' => '/report',
            'revision' => $this->action('definitions.show')['revision'],
        ];
        $this->post('/admin/tools?edit=', $fields);
        self::assertResponseStatusCodeSame(422);
        $tool = $this->action('definitions.show')['definition']->connections[0]->tools[0];
        self::assertSame('Read a report', $tool->description);
        $tool->state = 'hold';
        $tool->policy = 'deny';
        $fields['revision'] = $this->action('tools.save', ['definition' => $tool, 'connection' => 'api'])['revision'];
        $fields['access'] = 'hold';
        $this->post('/admin/tools?edit=rp_read', $fields);
        self::assertResponseRedirects('/admin/tools', 303);
        $updated = $this->action('definitions.show')['definition']->connections[0]->tools[0];
        self::assertSame($fields['description'], $updated->description);
        self::assertSame('deny', $updated->policy);
        self::assertSame('hold', $updated->state);
    }

    public function testVisibilityRespectsExactOverridesAndKeepsWildcardCandidates(): void
    {
        $member = new Principal('member', 'Member', []);
        $names = ['read' => new Policy(Decision::Permit)];
        $options = new DiscoveryOptions(0, true, $names, levels: ['read' => 'hidden']);
        self::assertFalse($options->visible($member, new Policy(), Decision::Deny));
        $options = new DiscoveryOptions(0, true, ['*' => new Policy(Decision::Permit)], levels: ['read' => 'hidden']);
        self::assertTrue($options->visible($member, new Policy(), Decision::Deny));
    }

    public function testReopeningWorkflowRetainsStepDataAndConditions(): void
    {
        $this->signIn();
        $this->service();
        $schema = (object) [
            'type' => 'object', 'properties' => (object) ['active' => (object) ['type' => 'boolean']],
            'additionalProperties' => false,
        ];
        $condition = (object) ['value' => '{input.active}', 'equals' => true];
        $this->action('tools.save', ['definition' => (object) [
            'name' => 'conditional', 'description' => 'Check reports', 'prefix' => 'wk', 'inputSchema' => $schema,
            'steps' => [(object) [
                'id' => 'first', 'tool' => 'rp_read', 'arguments' => new \stdClass(), 'when' => $condition,
            ]],
        ]]);
        $page = $this->get('/admin/workflows?edit=wk_conditional');
        self::assertResponseIsSuccessful();
        foreach (['arguments' => new \stdClass(), 'when' => $condition] as $name => $expected) {
            $field = $page->filterXPath('//textarea[@name="steps[0][' . $name . ']"]');
            self::assertJsonStringEqualsJsonString(json_encode($expected), $field->text());
        }
    }

    public function testToolsProvideParameterChoicesForWorkflowSteps(): void
    {
        $this->signIn();
        $this->service();
        $operation = $this->action('definitions.show')['definition']->connections[0]->tools[0];
        $operation->inputSchema = (object) [
            'type' => 'object', 'properties' => (object) [
                'project' => (object) ['type' => 'string'],
                'archived' => (object) ['type' => 'boolean'],
            ], 'required' => ['project'], 'additionalProperties' => false,
        ];
        $this->action('tools.save', ['definition' => $operation, 'connection' => 'api']);
        $page = $this->get('/admin/workflows?edit=');
        $option = $page->filterXPath('//datalist/option[@value="rp_read"]');
        self::assertSame('["project","archived"]', $option->attr('data-parameters'));
        self::assertCount(1, $page->filterXPath('//template[@id="input-field"]'));
        self::assertCount(1, $page->filterXPath('//textarea[@name="schema"]'));
        self::assertSame(0, $this->upstream->getRequestsCount());
    }

    public function testFirstToolLeadsToAnHttpConnection(): void
    {
        $this->signIn();
        $page = $this->get('/admin/tools?edit=');
        self::assertCount(1, $page->filterXPath('//a[@href="/admin/connections?edit=&type=http"]'));
        $page = $this->get('/admin/connections?edit=&type=http');
        self::assertSame('http', $page->filterXPath('//select[@name="type"]/option[@selected]')->attr('value'));
    }
}
