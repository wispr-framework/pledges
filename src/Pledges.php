<?php

declare(strict_types=1);

namespace Wispr\Pledges;

/**
 * Promises, and nothing more.
 *
 * The application never holds a euro: it records who promised what, tells
 * everyone when the target is reached, and lets the organiser confirm what
 * actually arrived. Keeping custody out of the code is what keeps the operator
 * out of payment-services regulation.
 *
 * Money is integer cents everywhere. A float never touches an amount.
 */
final class Pledges
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly string $table = 'pledges',
        private readonly int $minimumMinor = 500,
    ) {
        if (preg_match('/^[a-z_][a-z0-9_]*$/i', $this->table) !== 1) {
            throw new PledgesError('E_PLEDGES_TABLE', "Invalid table name: {$this->table}.");
        }
    }

    /**
     * @throws PledgesError when the amount is under the minimum, or the target is already covered
     */
    public function pledge(
        int $targetId,
        int $targetMinor,
        int $amountMinor,
        string $name,
        ?string $email = null,
        string $currency = 'EUR',
    ): Pledge {
        if ($targetId <= 0) {
            throw new PledgesError('E_PLEDGES_TARGET', 'A pledge needs a target.');
        }

        if ($amountMinor <= 0) {
            throw new PledgesError('E_PLEDGES_AMOUNT', 'A pledge must be positive.');
        }

        $summary = $this->summary($targetId, $targetMinor);

        // The minimum yields to what is left: on a €17 gift with €10 promised, the last
        // contribution is €7, and refusing it would make the gift impossible to cover.
        // The floor is therefore the smaller of the two.
        $floor = min($this->minimumMinor, $summary->remainingMinor());

        if ($amountMinor < $floor) {
            throw new PledgesError(
                'E_PLEDGES_MINIMUM',
                'The minimum contribution here is ' . $this->minimum($floor) . '.',
                'Smaller amounts are refused so a list does not fill with promises of a few cents; '
                . 'the last contribution may be whatever is left.',
            );
        }

        if ($summary->funded()) {
            throw new PledgesError(
                'E_PLEDGES_FULL',
                'This gift is already fully covered.',
                'Pledge against another gift, or propose a thank-you pot.',
            );
        }

        if ($amountMinor > $summary->remainingMinor()) {
            throw new PledgesError(
                'E_PLEDGES_OVER',
                'That would exceed the price: ' . $this->minimum($summary->remainingMinor()) . ' left.',
                'Cap the amount at what is left; over-funding is a different feature.',
            );
        }

        $token = bin2hex(random_bytes(16));
        $now = gmdate('Y-m-d H:i:s');

        $statement = $this->pdo->prepare(
            "INSERT INTO {$this->table} (target_id, name, email, amount_minor, currency, token, status, created_at)
             VALUES (:target_id, :name, :email, :amount, :currency, :token, :status, :created_at)",
        );

        $ok = $statement !== false && $statement->execute([
            'target_id' => $targetId,
            'name' => $name,
            'email' => $email,
            'amount' => $amountMinor,
            'currency' => $currency,
            'token' => $token,
            'status' => Pledge::PLEDGED,
            'created_at' => $now,
        ]);

        if (!$ok) {
            throw new PledgesError('E_PLEDGES_WRITE', 'The pledge could not be written.');
        }

        return new Pledge(
            (int) $this->pdo->lastInsertId(),
            $targetId,
            $name,
            $email,
            $amountMinor,
            $currency,
            $token,
            Pledge::PLEDGED,
            $now,
        );
    }

    /** A promise withdrawn, freeing the amount for somebody else. */
    public function cancel(string $token): bool
    {
        return $this->transition($token, Pledge::PLEDGED, Pledge::CANCELLED, 'paid_at', null);
    }

    /** The organiser confirmed the money arrived. */
    public function pay(string $token): bool
    {
        return $this->transition($token, Pledge::PLEDGED, Pledge::PAID, 'paid_at', gmdate('Y-m-d H:i:s'));
    }

    public function summary(int $targetId, int $targetMinor): Summary
    {
        $statement = $this->pdo->prepare(
            "SELECT status, COUNT(*) AS n, COALESCE(SUM(amount_minor), 0) AS total
             FROM {$this->table}
             WHERE target_id = :target AND status IN (:pledged, :paid)
             GROUP BY status",
        );

        $pledged = 0;
        $paid = 0;
        $contributors = 0;

        if ($statement !== false) {
            $statement->execute(['target' => $targetId, 'pledged' => Pledge::PLEDGED, 'paid' => Pledge::PAID]);

            foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $total = (int) $row['total'];
                $contributors += (int) $row['n'];

                if ($row['status'] === Pledge::PAID) {
                    $paid = $total;
                } else {
                    $pledged = $total;
                }
            }
        }

        return new Summary($targetMinor, $pledged + $paid, $paid, $contributors);
    }

    /** One promise, by the token in its link. */
    public function findByToken(string $token): ?Pledge
    {
        $statement = $this->pdo->prepare("SELECT * FROM {$this->table} WHERE token = :token");

        if ($statement === false || !$statement->execute(['token' => $token])) {
            return null;
        }

        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : self::hydrate($row);
    }

    /**
     * Everything promised on one gift, marked as received — the organiser's
     * blind action: they know the amount arrived, not who sent it.
     *
     * @return int the number of promises confirmed
     */
    public function confirmTarget(int $targetId): int
    {
        $statement = $this->pdo->prepare(
            "UPDATE {$this->table} SET status = :paid, paid_at = :now
             WHERE target_id = :target AND status = :pledged",
        );

        if ($statement === false) {
            return 0;
        }

        $statement->execute([
            'paid' => Pledge::PAID,
            'now' => gmdate('Y-m-d H:i:s'),
            'target' => $targetId,
            'pledged' => Pledge::PLEDGED,
        ]);

        return $statement->rowCount();
    }

    /** @return list<Pledge> */
    /**
     * One promise, confirmed — for an organiser matching a transfer to its reference.
     *
     * Scoped by target as well as by id: a promise that belongs to somebody else's gift
     * changes nothing, whatever number is posted.
     */
    public function confirmOne(int $pledgeId, int $targetId): bool
    {
        $statement = $this->pdo->prepare(
            "UPDATE {$this->table} SET status = :paid, paid_at = :now
             WHERE id = :id AND target_id = :target AND status = :pledged",
        );

        if ($statement === false) {
            return false;
        }

        $statement->execute([
            'paid' => Pledge::PAID,
            'now' => gmdate('Y-m-d H:i:s'),
            'id' => $pledgeId,
            'target' => $targetId,
            'pledged' => Pledge::PLEDGED,
        ]);

        return $statement->rowCount() === 1;
    }

    public function pledges(int $targetId): array
    {
        $statement = $this->pdo->prepare(
            "SELECT * FROM {$this->table} WHERE target_id = :target ORDER BY id",
        );

        if ($statement === false) {
            throw new PledgesError('E_PLEDGES_READ', 'The pledges could not be read.');
        }

        $statement->execute(['target' => $targetId]);
        $pledges = [];

        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $pledges[] = self::hydrate($row);
        }

        return $pledges;
    }

    /**
     * Withdraws promises older than a date. Called from a scheduled task: a
     * promise nobody honours must stop blocking the gift.
     */
    public function expire(\DateTimeImmutable $before, ?int $targetId = null): int
    {
        $sql = "UPDATE {$this->table} SET status = :cancelled
                WHERE status = :pledged AND created_at < :before";
        $parameters = [
            'cancelled' => Pledge::CANCELLED,
            'pledged' => Pledge::PLEDGED,
            'before' => $before->format('Y-m-d H:i:s'),
        ];

        if ($targetId !== null) {
            $sql .= ' AND target_id = :target';
            $parameters['target'] = $targetId;
        }

        $statement = $this->pdo->prepare($sql);

        return $statement !== false && $statement->execute($parameters) ? $statement->rowCount() : 0;
    }

    private function transition(string $token, string $from, string $to, string $extraColumn, ?string $extraValue): bool
    {
        $set = "status = :to";
        $parameters = ['token' => $token, 'from' => $from, 'to' => $to];

        if ($extraValue !== null) {
            $set .= ", {$extraColumn} = :extra";
            $parameters['extra'] = $extraValue;
        }

        $statement = $this->pdo->prepare(
            "UPDATE {$this->table} SET {$set} WHERE token = :token AND status = :from",
        );

        return $statement !== false && $statement->execute($parameters) && $statement->rowCount() === 1;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): Pledge
    {
        return new Pledge(
            (int) $row['id'],
            (int) $row['target_id'],
            (string) $row['name'],
            $row['email'] === null ? null : (string) $row['email'],
            (int) $row['amount_minor'],
            (string) $row['currency'],
            (string) $row['token'],
            (string) $row['status'],
            (string) $row['created_at'],
            $row['paid_at'] === null ? null : (string) $row['paid_at'],
        );
    }

    private function minimum(int $minor): string
    {
        return number_format($minor / 100, 2, '.', ' ') . ' €';
    }
}
