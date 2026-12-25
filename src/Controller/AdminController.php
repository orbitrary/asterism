<?php

declare(strict_types=1);

namespace App\Controller;

use App\Access\Principal;
use App\Account\Account;
use App\Account\BrowserSession;
use App\Admin\AdminForms;
use App\Admin\Administration;
use App\Admin\DefinitionEditor;
use App\Admin\EditorDraft;
use App\Configuration\GatewayConfig;
use App\Credentials\ServiceSecrets;
use App\Transport\Portal;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** Render server-side administration. Every action is checked by the same domain layer as the API and CLI. */
final readonly class AdminController
{
    public function __construct(
        private Portal $portal,
        private Administration $admin,
        private AdminForms $forms,
        private BrowserSession $browser,
    ) {
    }

    /** Route allowlist also restricts template selection. */
    #[Route(
        '/admin/{section}',
        name: 'portal_admin',
        requirements: ['section' => 'connections|tools|workflows|users|settings|sync|logs'],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, string $section = 'connections'): Response
    {
        return $this->portal->handle($request, function (
            GatewayConfig $config,
            ?Account $user
        ) use (
            $request,
            $section,
        ) {
            $actor = $user->principal($this->browser->profile($request->getSession(), $config, $user));

            return $this->dispatch($request, $section, $user, $actor);
        }, 'admin');
    }

    /** Redirect successful writes so a refresh cannot repeat discovery or undo a subsequent edit. */
    private function dispatch(Request $request, string $section, Account $user, Principal $actor): Response
    {
        $query = $request->query;
        $error = null;
        if ($request->isMethod('POST')) {
            try {
                $action = $request->request->getString('action');
                $input = $this->forms->read($request, $action);
                $result = $this->admin->run($action, $input, $actor);
                $session = $request->getSession();
                $session->set('notice', 'discover' === $action ? 'discovered' : 'saved');
                if ('discover' === $action) {
                    $session->set('notice_count', $result['count']);
                }
                $filters = array_intersect_key($query->all(), array_flip(['connection', 'search', 'page', 'user']));
                $url = '/admin/' . $section . ($filters ? '?' . http_build_query($filters) : '');

                return new RedirectResponse($url, 303);
            } catch (\DomainException $failure) {
                $error = $failure->getMessage();
            }
        }
        $context = compact('section', 'user', 'error');
        $context['draft'] = $error && 'conflict' !== $error && $query->has('edit')
            ? EditorDraft::read($request) : [];
        if ('users' === $section || 'connections' === $section) {
            $context += $this->admin->run('users.list', new \stdClass(), $actor);
        } elseif ('logs' === $section) {
            $category = $query->getString('category');
            $context['category'] = $category;
            $context += $this->admin->run('logs.list', (object) compact('category'), $actor);
        } elseif ('settings' === $section || 'sync' === $section) {
            $context += $this->admin->run('settings.show', new \stdClass(), $actor);
        }
        if (in_array($section, ['connections', 'tools', 'workflows', 'sync'], true)) {
            $context += $this->definitions($request, $section, $actor);
        }

        return $this->portal->render($request, 'admin/' . $section, $context, $error ? 422 : 200);
    }

    /** @return array<string,mixed> Filter before pagination, without triggering discovery. */
    private function definitions(Request $request, string $section, Principal $actor): array
    {
        $context = $this->admin->run('definitions.show', new \stdClass(), $actor);
        $doc = $context['definition'];
        $query = $request->query;
        $context['editing'] = $query->has('edit');
        $edit = $query->getString('edit');
        $context['node'] = new \stdClass();
        $context['defaultType'] = $query->getString('type', 'mcp');
        if ('connections' === $section && '' !== $edit) {
            $context['node'] = $node = DefinitionEditor::service($doc, $edit);
            $reference = $node->auth->credentials ?? ServiceSecrets::reference($edit);
            $context['locked'] = ServiceSecrets::locked($reference);
            $context['advanced'] = isset($node->auth->providers) || $reference !== ServiceSecrets::reference($edit);
        }
        if (!in_array($section, ['tools', 'workflows'], true)) {
            return $context;
        }
        $connection = $query->getString('connection');
        $search = trim($query->getString('search'));
        $filter = $context['editing'] ? new \stdClass() : (object) compact('connection', 'search');
        $context['viewer'] = $query->getString('user');
        $context['personal'] = [];
        foreach ($doc->connections as $service) {
            if (
                in_array($service->type, ['mcp', 'openapi'], true)
                && 'personal' === ($service->discovery->scope ?? 'personal')
            ) {
                $context['personal'] = $this->admin->run('users.list', new \stdClass(), $actor)['users'];
                if ('' !== $context['viewer'] && $actor->id !== $context['viewer']) {
                    $filter->user = $context['viewer'];
                }
                break;
            }
        }
        $rows = $this->admin->run('tools.list', $filter, $actor)['tools'];
        if ('workflows' === $section && !$context['editing']) {
            $rows = array_values(array_filter($rows, static fn ($row) => $row['workflow']));
        }
        $pages = max(1, (int) ceil(count($rows) / 50));
        $page = min($pages, max(1, $query->getInt('page', 1)));
        $context['rows'] = $context['editing'] ? $rows : array_slice($rows, ($page - 1) * 50, 50);
        if ('' !== $edit) {
            foreach ([$doc, ...$doc->connections] as $node) {
                foreach ($node->tools ?? [] as $tool) {
                    if (
                        isset($tool->name) && ($node->prefix ?? $tool->prefix) . '_' . $tool->name === $edit
                        && ('workflows' === $section ? isset($tool->steps) : isset($tool->method))
                    ) {
                        $context['node'] = $tool;
                        $connection = $node->id ?? '';
                    }
                }
            }
            if (!isset($context['node']->name)) {
                throw new \DomainException('invalid_definition');
            }
        }

        return $context + compact('connection', 'search', 'pages', 'page');
    }
}
