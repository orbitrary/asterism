<?php

declare(strict_types=1);

namespace App\Assistant;

use App\Catalog\Entry;

/**
 * Rank locally before projecting schemas. Keep at most the configured number of candidates in memory.
 *
 * @phpstan-import-type Candidate from ToolContext
 */
final class Shortlist
{
    /** @var array<array-key, true> */
    private readonly array $identifiers;
    /** @var array<array-key, true> */
    private readonly array $lowercase;
    /** @var list<string> */
    private readonly array $terms;
    /** @var \SplPriorityQueue<array{int, int}, Candidate> */
    private readonly \SplPriorityQueue $best;
    private int $seen = 0;

    /** Bound scoring work even for questions containing thousands of distinct words. */
    public function __construct(#[\SensitiveParameter] string $question, private readonly int $limit)
    {
        $lower = mb_strtolower($question);
        preg_match_all('/[a-z0-9][a-z0-9_.-]*/i', $question, $matches);
        $names = array_map(static fn (string $word): string => rtrim($word, '.'), $matches[0]);
        $this->identifiers = array_fill_keys($names, true);
        $this->lowercase = array_change_key_case($this->identifiers);
        $terms = preg_split('/[^\p{L}\p{N}]+/u', $lower, flags: PREG_SPLIT_NO_EMPTY);
        $this->terms = array_slice(array_unique($terms), 0, 32);
        $this->best = new \SplPriorityQueue();
    }

    /**
     * @param iterable<Candidate> $candidates
     * @return list<Candidate> Best matches first, without projecting unused schemas.
     */
    public function search(iterable $candidates): array
    {
        foreach ($candidates as $candidate) {
            if ($candidate instanceof Entry) {
                $this->consider($candidate->operation->name, $candidate->operation->description, $candidate);
            } else {
                $this->consider($candidate['name'], $candidate['description'], $candidate);
            }
        }

        return array_reverse(iterator_to_array($this->best, false));
    }

    /** Report an incomplete search even when the most relevant matches fit the prompt. */
    public function limited(): bool
    {
        return $this->seen > $this->limit;
    }

    /**
     * Prefer explicit identifiers, then words in names and descriptions. Evict later ties first.
     *
     * @param Candidate $candidate
     */
    private function consider(string $name, string $description, Entry|array $candidate): void
    {
        $lower = strtolower($name);
        $description = mb_strtolower(mb_strcut($description, 0, 4096));
        $score = isset($this->identifiers[$name]) ? 2000 : (isset($this->lowercase[$lower]) ? 1000 : 0);
        $words = preg_split('/[_.-]/', $lower);
        foreach ($this->terms as $term) {
            $score += in_array($term, $words, true) ? 8 : (str_contains($lower, $term) ? 3 : 0);
            $score += (int) str_contains($description, $term);
        }
        $this->best->insert($candidate, [-$score, ++$this->seen]);
        if ($this->best->count() > $this->limit) {
            $this->best->extract();
        }
    }
}
