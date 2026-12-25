<?php

declare(strict_types=1);

namespace App\Logging;

use App\Configuration\Settings;
use App\Storage\Database;
use App\Storage\Vault;

/** Bounded, structured administration log. Never parse raw Symfony or server logs. */
final readonly class EventLog
{
    public function __construct(
        private Database $db,
        private Vault $vault,
        private Settings $settings,
        private RequestId $requests,
    ) {
    }

    /** @param array<string,int|string|null> $fields Only application-selected metadata. */
    public function record(string $category, string $event, array $fields = []): void
    {
        try {
            $id = sprintf('%016d', (int) (microtime(true) * 1e6)) . bin2hex(random_bytes(6));
            $data = ['event' => $event, 'request_id' => $this->requests->current()] + $fields;
            $this->db->run('INSERT INTO asterism_events (id,recorded,category,payload) VALUES (?,?,?,?)', [
                $id, time(), $category, json_encode($data, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
            if (1 === random_int(1, 32)) {
                $cut = $this->db->run('SELECT id FROM asterism_events ORDER BY id DESC LIMIT 1 OFFSET 1999');
                $this->db->run('DELETE FROM asterism_events WHERE id < ? OR recorded < ?', [
                    $cut->fetchColumn() ?: '', time() - 2592000,
                ]);
            }
        } catch (\Throwable) {
            // A completed mutation must never be retried on account of a failed log write.
        }
    }

    /** Debug text is kept encrypted for 24 hours, only after input and output disclosure checks succeeded. */
    public function advice(
        string $model,
        #[\SensitiveParameter] string $question,
        #[\SensitiveParameter] string $answer,
    ): void {
        $fields = ['model' => $model];
        try {
            if ('1' === $this->settings->values()['ASTERISM_ASK_DEBUG']) {
                $id = bin2hex(random_bytes(16));
                $this->vault->put('ask-debug', $id, [
                    'question' => mb_substr($question, 0, 8192), 'answer' => mb_substr($answer, 0, 16384),
                ], time() + 86400);
                $fields['debug'] = $id;
            }
        } catch (\Throwable) {
            // Keep the usage event even when optional debugging is unavailable.
        }
        $this->record('ask', 'answer', $fields);
    }

    /** @return list<array<string,mixed>> Most recent matching events, with any unexpired debug detail. */
    public function recent(string $category = ''): array
    {
        $sql = 'SELECT * FROM asterism_events WHERE recorded >= ?';
        $values = [time() - 2592000];
        if ('' !== $category) {
            $sql .= ' AND category = ?';
            $values[] = $category;
        }
        $events = [];
        foreach ($this->db->run($sql . ' ORDER BY id DESC LIMIT 200', $values)->fetchAll() as $row) {
            $data = json_decode($row['payload'], true, flags: JSON_THROW_ON_ERROR);
            $detail = isset($data['debug']) ? $this->vault->get('ask-debug', $data['debug']) : null;
            unset($data['debug']);
            $events[] = ['time' => gmdate(DATE_ATOM, $row['recorded']), 'category' => $row['category']]
                + $data + ($detail ?? []);
        }

        return $events;
    }
}
