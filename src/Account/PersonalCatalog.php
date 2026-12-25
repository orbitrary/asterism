<?php

declare(strict_types=1);

namespace App\Account;

use App\Catalog\Catalog;
use App\Catalog\Entry;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Bind personal restrictions and filtered pages to a single policy-checked view of the gateway. */
#[Exclude]
final readonly class PersonalCatalog
{
    private const LIMIT = 50;
    /** @var array<string,Entry> */
    private array $tools;

    public function __construct(private Catalog $catalog)
    {
        $this->tools = iterator_to_array($catalog->entries());
    }

    /** Block only a visible name. A form cannot grant a permission by supplying a different identifier. */
    public function includes(string $item): bool
    {
        [$kind, $id] = array_pad(explode(':', $item, 2), 2, '');

        return match ($kind) {
            'connection' => isset($this->catalog->services[$id]),
            'tool' => isset($this->tools[$id]),
            default => false,
        };
    }

    /** @return array<string,mixed> Keep a missing listing visible without disclosing any hidden tool. */
    public function page(string $connection, string $search, int $number): array
    {
        $search = trim($search);
        $matches = array_filter($this->tools, static function (Entry $entry) use ($connection, $search) {
            $tool = $entry->operation;

            return ('' === $connection || $connection === $entry->service->id)
                && ('' === $search || false !== mb_stripos($tool->name . ' ' . $tool->description, $search));
        });
        $pages = max(1, (int) ceil(count($matches) / self::LIMIT));
        $page = max(1, min($number, $pages));
        $groups = $choices = [];
        foreach ($this->catalog->services as $service) {
            $id = $service['id'];
            $choices[$id] = $service + ['published' => $this->catalog->service($id)->published];
            if ('' === $connection || $id === $connection) {
                $groups[$id] = $choices[$id] + ['tools' => [], 'failure' => $this->catalog->failures()[$id] ?? null];
            }
        }
        foreach (array_slice($matches, ($page - 1) * self::LIMIT, self::LIMIT) as $entry) {
            $groups[$entry->service->id]['tools'][] = $entry->describe('compact');
        }
        if ('' !== $search || $pages > 1) {
            $groups = array_filter(
                $groups,
                static fn ($group) => $group['tools'] || ('' === $search && $group['failure']),
            );
        }

        return compact('groups', 'choices', 'connection', 'search', 'pages', 'page');
    }
}
