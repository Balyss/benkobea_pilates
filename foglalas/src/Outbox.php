<?php
declare(strict_types=1);

/** Kimenő levelek várólistája (emails tábla). Elküldés után a sor törlődik. */
final class Outbox
{
    private const MAX_ATTEMPTS = 6;
    private const RETRY_MINUTES = 10;

    public function __construct(private PDO $db) {}

    /** @param array{to: string, subject: string, text: string, html: string} $m */
    public function add(array $m): void
    {
        $this->run(
            'INSERT INTO emails (recipient, subject, body_text, body_html, next_try_at, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$m['to'], $m['subject'], $m['text'], $m['html'], $this->time(), $this->time()]
        );
    }

    /**
     * Elküldi az esedékes leveleket. Előbb lefoglalja a sort, ezért két egyszerre futó kérés
     * nem küldi el kétszer ugyanazt. @param Closure(array): void $send hiba esetén kivételt dob
     */
    public function flush(Closure $send, int $limit = 100): int
    {
        $sent = 0;
        $due = $this->run(
            'SELECT id FROM emails WHERE next_try_at <= ? AND attempts < ? ORDER BY id LIMIT ' . $limit,
            [$this->time(), self::MAX_ATTEMPTS]
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($due as $id) {
            $claimed = $this->run(
                'UPDATE emails SET attempts = attempts + 1, next_try_at = ? WHERE id = ? AND next_try_at <= ? AND attempts < ?',
                [$this->time('+' . self::RETRY_MINUTES . ' minutes'), $id, $this->time(), self::MAX_ATTEMPTS]
            )->rowCount();
            if (!$claimed) {
                continue;
            }
            $m = $this->run('SELECT * FROM emails WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
            try {
                $send(['to' => $m['recipient'], 'subject' => $m['subject'], 'text' => $m['body_text'], 'html' => $m['body_html']]);
            } catch (Throwable $e) {
                error_log('Levélküldési hiba: ' . $e->getMessage());
                $this->run('UPDATE emails SET last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 500), $id]);
                continue;
            }
            $this->run('DELETE FROM emails WHERE id = ?', [$id]);
            $sent++;
        }
        return $sent;
    }

    /** Levelek, amelyeket már legalább egyszer nem sikerült elküldeni. */
    public function failed(): array
    {
        return $this->run('SELECT id, recipient, subject, last_error FROM emails WHERE last_error IS NOT NULL ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A sikertelenek azonnal újra sorra kerülnek. */
    public function retry(): void
    {
        $this->run('UPDATE emails SET attempts = 0, next_try_at = ? WHERE last_error IS NOT NULL', [$this->time()]);
    }

    /** Az egy évnél régebbi, el nem küldött levelek törlése. */
    public function purge(): void
    {
        $this->run('DELETE FROM emails WHERE created_at < ?', [$this->time('-1 year')]);
    }

    public function drop(int $id): void
    {
        $this->run('DELETE FROM emails WHERE id = ? AND last_error IS NOT NULL', [$id]);
    }

    private function time(string $shift = 'now'): string
    {
        return (new DateTimeImmutable($shift, new DateTimeZone('Europe/Budapest')))->format('Y-m-d H:i:s');
    }

    private function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st;
    }
}
