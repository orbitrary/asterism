<?php

declare(strict_types=1);

namespace App\Tests\Account;

use App\Tests\Fixtures\PortalCase;

/** Personal browsing uses the same visibility decisions as an API call. */
final class AccessViewTest extends PortalCase
{
    public function testSearchAndPaginationDoNotRevealHiddenOperations(): void
    {
        $this->signIn();
        $this->service();
        $tools = [];
        for ($i = 1; $i <= 52; $i++) {
            $tools[] = (object) [
                'name' => 'report_' . $i, 'description' => 'Find entry ' . $i, 'method' => 'GET', 'path' => '/' . $i,
                'access' => 52 === $i ? 'hidden' : 'permit',
            ];
        }
        $this->action('connections.save', ['definition' => (object) [
            'id' => 'stats', 'prefix' => 'st', 'type' => 'http', 'server' => 'https://stats.example.org',
            'name' => 'Dashboard', 'tools' => $tools,
        ]]);
        $first = $this->get('/account/access?connection=stats');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('rp_read', $first->text());
        self::assertStringContainsString('st_report_1', $first->text());
        self::assertStringNotContainsString('st_report_51', $first->text());
        $last = $this->get('/account/access?connection=stats&page=2');
        self::assertStringContainsString('st_report_51', $last->text());
        self::assertStringNotContainsString('st_report_52', $last->text());
        $match = $this->get('/account/access?search=entry%2042');
        self::assertStringContainsString('st_report_42', $match->text());
        self::assertStringContainsString('Find entry 42', $match->text());
        self::assertStringNotContainsString('st_report_41', $match->text());
        $this->post('/account/access', ['action' => 'block', 'item' => 'tool:st_report_52']);
        self::assertResponseStatusCodeSame(400);
        self::assertStringNotContainsString('st_report_52', $this->get('/account/access')->text());
    }

    public function testAdminRetainsQuotedGroupsIncludingDirectoryNames(): void
    {
        $this->signIn();
        $member = $this->action('users.create', ['email' => 'reviewer@example.org'])['user'];
        $names = ['reviewers', 'cn=News,ou=Groups,dc=example,dc=org', 'Region "North"'];
        $this->action('users.assign', ['id' => $member['id'], 'role' => 'user', 'groups' => $names]);
        $page = $this->get('/admin/users');
        $groups = $page->filterXPath('//tr[contains(., "reviewer@example.org")]//input[@name="groups"]')->attr('value');
        $this->post('/admin/users', [
            'action' => 'users.assign', 'id' => $member['id'], 'role' => 'user', 'groups' => $groups,
        ]);
        self::assertResponseRedirects('/admin/users', 303);
        self::assertSame($names, $this->accounts->require($member['id'])->groups);
        $this->service();
        $this->post('/admin/connections?edit=api', [
            'action' => 'connections.save', 'type' => 'http', 'id' => 'api', 'prefix' => 'rp', 'name' => 'Reports',
            'server' => 'https://api.example.org', 'permit' => $groups,
            'revision' => $this->action('definitions.show')['revision'],
        ]);
        self::assertResponseRedirects('/admin/connections', 303);
        $page = $this->get('/admin/connections?edit=api');
        self::assertSame($names, $this->action('definitions.show')['definition']->connections[0]->permit);
        self::assertSame($groups, $page->filterXPath('//input[@name="permit"]')->attr('value'));
    }
}
