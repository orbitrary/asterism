<?php

declare(strict_types=1);

namespace App\Admin;

use App\Catalog\OpenApiSource;
use App\Configuration\Settings;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/** Translate browser fields into the same inputs accepted by the machine interfaces. */
final readonly class AdminForms
{
    public function __construct(private Settings $settings)
    {
    }

    /** Ignore form-only fields and do not round-trip masked credentials. */
    public function read(Request $request, string $action): \stdClass
    {
        $fields = $request->request->all();
        unset($fields['csrf'], $fields['action']);
        if ('settings.update' === $action) {
            return $this->settings($fields);
        }
        if ('definitions.replace' === $action) {
            $fields['definition'] = ExchangeFiles::decode($request->request->getString('definition'));
        }
        if ('permissions.set' === $action) {
            if (isset($fields['select'])) {
                $fields['select'] = $request->request->getBoolean('select');
            }
            foreach (['permit', 'deny'] as $name) {
                if (isset($fields[$name])) {
                    $fields[$name] = self::groups($request->request->getString($name));
                }
            }
        }
        if ('users.assign' === $action) {
            $fields['groups'] = self::groups($request->request->getString('groups'));
        }
        if ('users.create' === $action && '' === ($fields['password'] ?? '')) {
            unset($fields['password']);
        }
        if (in_array($action, ['connections.save', 'tools.save'], true)) {
            $input = 'connections.save' === $action ? $this->connection($request) : $this->tool($request);
            if ($request->query->has('edit')) {
                $input->edit = $request->query->getString('edit');
            }

            return $input;
        }

        return (object) $fields;
    }

    /** @param array<string,mixed> $fields */
    private function settings(#[\SensitiveParameter] array $fields): \stdClass
    {
        $patch = [];
        foreach ($this->settings->fields() as $name => $info) {
            if (isset($fields['clear_' . $name])) {
                $patch[$name] = null;
            } elseif (isset($fields[$name]) && ($fields[$name] !== $info['value'] || $info['locked'])) {
                $patch[$name] = $fields[$name];
            }
        }

        return (object) $patch;
    }

    /** Preserve advanced credential plans and existing selectors unless explicitly edited. */
    private function connection(Request $request): \stdClass
    {
        $form = $request->request;
        $node = (object) [
            'id' => $form->getString('id'), 'name' => $form->getString('name'),
            'prefix' => $form->getString('prefix'), 'type' => $form->getString('type'),
        ];
        self::rules($request, $node);
        $input = (object) ['definition' => $node, 'revision' => $form->getString('revision')];
        if ('virtual' !== $node->type) {
            $node->server = rtrim($form->getString('server'), '/');
            $method = $form->getString('authentication', 'advanced');
            if ('advanced' === $method && ($auth = trim($form->getString('auth')))) {
                $node->auth = ExchangeFiles::decode($auth);
            } elseif (in_array($method, ['bearer', 'basic', 'token', 'custom'], true)) {
                $node->auth = (object) ['type' => $method];
                if ('custom' === $method) {
                    $node->auth->header = $form->getString('header');
                }
                $node->auth->credentials = \App\Credentials\ServiceSecrets::reference($node->id);
            }
            if (isset($node->auth) && '' !== $value = $form->getString('credential')) {
                $input->credential = $value;
            }
        }
        if (in_array($node->type, ['mcp', 'openapi'], true)) {
            $node->discovery = ExchangeFiles::decode($form->getString('discovery', '{}'));
            unset($node->discovery->scope);
        }
        if ('openapi' === $node->type && ($specs = trim($form->getString('specs')))) {
            $node->specs = $specs;
            $input->specification = null;
        }
        if ('openapi' !== $node->type || $form->getBoolean('clear_specification')) {
            $input->specification = null;
        }
        $file = $request->files->get('specification');
        if ($file) {
            if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize() > OpenApiSource::MAX_BYTES) {
                throw new \DomainException('invalid_definition');
            }
            $input->specification = $file->getContent();
        }
        if ($tools = trim($form->getString('tools'))) {
            $node->tools = self::json($tools);
        }

        return $input;
    }

    /** Build steps in their submitted order. Empty argument objects are optional. */
    private function tool(Request $request): \stdClass
    {
        $form = $request->request;
        $node = (object) ['name' => $form->getString('name'), 'description' => $form->getString('description')];
        $input = (object) ['definition' => $node, 'revision' => $form->getString('revision')];
        if ('' !== $form->getString('connection')) {
            $input->connection = $form->getString('connection');
        } else {
            $node->prefix = $form->getString('prefix');
        }
        self::rules($request, $node);
        if ($schema = trim($form->getString('schema'))) {
            $node->inputSchema = ExchangeFiles::decode($schema);
        }
        if ('workflow' === $form->getString('kind')) {
            $node->steps = [];
            foreach ($form->all('steps') as $step) {
                if (!is_array($step) || count(array_filter($step, 'is_string')) !== count($step)) {
                    throw new \DomainException('invalid_definition');
                }
                $row = (object) ['id' => $step['id'] ?? '', 'tool' => $step['tool'] ?? ''];
                foreach (['arguments', 'when'] as $name) {
                    if ($value = trim($step[$name] ?? '')) {
                        $row->$name = ExchangeFiles::decode($value);
                    }
                }
                $node->steps[] = $row;
            }
            if ('' !== $output = trim($form->getString('output'))) {
                $node->output = self::json($output);
            }
        } else {
            $node->method = $form->getString('method');
            $node->path = $form->getString('path');
        }

        return $input;
    }

    /** Keep group vetoes independent from the selected level. */
    private static function rules(Request $request, \stdClass $node): void
    {
        foreach (['permit', 'deny'] as $key) {
            if ($groups = self::groups($request->request->getString($key))) {
                $node->$key = $groups;
            }
        }
        $level = $request->request->getString('access', 'inherit');
        if ('inherit' !== $level) {
            $node->access = $level;
        }
    }

    /** @return list<string> */
    private static function groups(string $text): array
    {
        if ('' === trim($text)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($value) => trim($value ?? ''), str_getcsv($text, ',', '"', '')),
            static fn ($name) => '' !== $name
        ));
    }

    /** JSON scalar outputs and selector arrays must retain their exact types. */
    private static function json(string $value): mixed
    {
        try {
            return json_decode($value, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \DomainException('invalid_definition');
        }
    }
}
