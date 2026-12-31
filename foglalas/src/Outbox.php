<?php
declare(strict_types=1);

/** A kapcsolat a levél átadása után szakadt meg, ezért nem tudni, hogy a levél elment-e. */
final class UnknownOutcome extends RuntimeException {}

/**
 * Kimenő levelek várólistája (emails tábla). Elküldés után a sor törlődik.
 *
 * Bizonytalan levél: attempts > 0, de nincs last_error, vagyis a küldés elkezdődött, és nem tudni,
 * mi lett a vége. Ez magától nem megy ki újra, mert a vendég kétszer kaphatná meg.
 */
final class Outbox
{
    private const MAX_ATTEMPTS = 6;
    private const RETRY_MINUTES = 10;
    /** Ennél régebbi levél magától már nem megy ki, mert a másnapi levél félrevezető lehet. */
    private const MAX_AGE = '-1 day';
    /** Az oktatói oldalon látszó levelek. A most éppen küldött levél 10 percig nem számít bizonytalannak. */
    private const STUCK = '(last_error IS NOT NULL OR (attempts > 0 AND next_try_at <= ?) OR (attempts = 0 AND created_at <= ?))';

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
            'SELECT id FROM emails WHERE next_try_at <= ? AND attempts < ? AND (attempts = 0 OR last_error IS NOT NULL)
             AND created_at > ? ORDER BY id LIMIT ' . $limit,
            [$this->time(), self::MAX_ATTEMPTS, $this->time(self::MAX_AGE)]
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($due as $id) {
            $claimed = $this->run(
                'UPDATE emails SET attempts = attempts + 1, last_error = NULL, next_try_at = ? WHERE id = ? AND next_try_at <= ? AND attempts < ?
                 AND (attempts = 0 OR last_error IS NOT NULL)',
                [$this->time('+' . self::RETRY_MINUTES . ' minutes'), $id, $this->time(), self::MAX_ATTEMPTS]
            )->rowCount();
            if (!$claimed) {
                continue;
            }
            $m = $this->run('SELECT * FROM emails WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC);
            try {
                $send(['to' => $m['recipient'], 'subject' => $m['subject'], 'text' => $m['body_text'], 'html' => $m['body_html']]);
            } catch (UnknownOutcome $e) {
                error_log('Bizonytalan levélküldés: ' . $e->getMessage());
                continue;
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

    /** Elakadt levelek: sikertelen, bizonytalan (unknown = 1) vagy egy napnál régebbi. */
    public function failed(): array
    {
        return $this->run(
            'SELECT id, recipient, subject, last_error, created_at, (attempts > 0 AND last_error IS NULL) AS unknown
             FROM emails WHERE ' . self::STUCK . ' ORDER BY id',
            $this->stuckParams()
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Egy elakadt levél új levélként azonnal sorra kerül. */
    public function retry(int $id): void
    {
        $this->run(
            'UPDATE emails SET attempts = 0, last_error = NULL, next_try_at = ?, created_at = ? WHERE id = ? AND ' . self::STUCK,
            [$this->time(), $this->time(), $id, ...$this->stuckParams()]
        );
    }

    /** Az egy évnél régebbi, el nem küldött levelek törlése. */
    public function purge(): void
    {
        $this->run('DELETE FROM emails WHERE created_at < ?', [$this->time('-1 year')]);
    }

    public function drop(int $id): void
    {
        $this->run('DELETE FROM emails WHERE id = ? AND ' . self::STUCK, [$id, ...$this->stuckParams()]);
    }

    private function stuckParams(): array
    {
        return [$this->time(), $this->time(self::MAX_AGE)];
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
