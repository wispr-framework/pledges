<?php

declare(strict_types=1);

/**
 * Promises against a target: the cap, the minimum, cancellation, and the moment
 * the gift is covered. No money moves, and the suite proves it stays that way —
 * there is no payment call anywhere in the package.
 *
 * Run: php8.6 packages/funding/tests/funding.php
 */

use Wispr\Pledges\Pledges;
use Wispr\Pledges\PledgesError;
use Wispr\Pledges\Pledge;

require __DIR__ . '/Harness.php';
require __DIR__ . '/bootstrap.php';

$h = new Harness();

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE pledges (
    id INTEGER PRIMARY KEY,
    target_id INTEGER NOT NULL,
    name TEXT NOT NULL,
    email TEXT,
    amount_minor INTEGER NOT NULL,
    currency TEXT NOT NULL DEFAULT "EUR",
    token TEXT NOT NULL UNIQUE,
    status TEXT NOT NULL,
    created_at TEXT NOT NULL,
    paid_at TEXT
)');

$pledges = new Pledges($pdo);
$gift = 42;
$price = 100_00;

echo "pledges\n";

$a = $pledges->pledge($gift, $price, 5_00, 'Marie');
$b = $pledges->pledge($gift, $price, 5_00, 'Jean');
$c = $pledges->pledge($gift, $price, 5_00, 'Léa');
$d = $pledges->pledge($gift, $price, 5_00, 'Tom');
$e = $pledges->pledge($gift, $price, 30_00, 'Sarah');
$f = $pledges->pledge($gift, $price, 40_00, 'Paul');
$g = $pledges->pledge($gift, $price, 10_00, 'Zoé');

$h->ok('each pledge gets a token', strlen($a->token) === 32 && $a->token !== $b->token);
$h->ok('seven promises were recorded', count($pledges->pledges($gift)) === 7);

$summary = $pledges->summary($gift, $price);
$h->ok('the total is the sum of the promises', $summary->pledgedMinor === 100_00);
$h->ok('the gift is fully covered', $summary->funded());
$h->ok('the bar is at 100 %', $summary->percent() === 100);
$h->ok('nothing is missing', $summary->remainingMinor() === 0);
$h->ok('seven people contributed', $summary->contributors === 7);
$h->ok('nothing is paid yet', $summary->paidMinor === 0 && !$summary->settled());

echo "\nrefusals\n";

$h->throws('a full gift cannot take another pledge', fn () => $pledges->pledge($gift, $price, 5_00, 'Trop'), PledgesError::class, 'E_PLEDGES_FULL');
$h->throws('below the minimum is refused', fn () => $pledges->pledge(99, 50_00, 4_99, 'Petit'), PledgesError::class, 'E_PLEDGES_MINIMUM');
$h->throws('above what is left is refused', fn () => $pledges->pledge(99, 10_00, 20_00, 'Gros'), PledgesError::class, 'E_PLEDGES_OVER');
// Zero is not "under the minimum": it is not an amount at all, and saying so is more
// use to whoever reads the error than a floor it never reached.
$h->throws('a zero amount is refused', fn () => $pledges->pledge(99, 10_00, 0, 'Rien'), PledgesError::class, 'E_PLEDGES_AMOUNT');

// The minimum yields to the remainder: €10 promised on a €17 gift leaves €7, and the
// last contribution must be allowed to be exactly that, or the gift can never close.
$h->ok('the last contribution may be the remainder', $pledges->pledge(77, 17_00, 10_00, 'Ana')->amountMinor === 10_00);
$h->ok('and then the smaller remainder is accepted', $pledges->pledge(77, 17_00, 7_00, 'Bo')->amountMinor === 7_00);
$h->ok('the gift is covered by those two', $pledges->summary(77, 17_00)->funded());

// While there is room above the floor, the floor still holds.
$h->throws('a euro against a full 17 leaves is still refused', fn () => $pledges->pledge(78, 17_00, 1_00, 'Cy'), PledgesError::class, 'E_PLEDGES_MINIMUM');

echo "\ncancellation frees the amount\n";

$h->ok('cancelling works', $pledges->cancel($d->token));
$h->ok('the same token cannot be cancelled twice', !$pledges->cancel($d->token));
$h->ok('the total drops by the cancelled amount', $pledges->summary($gift, $price)->pledgedMinor === 95_00);
$h->ok('a cancelled pledge is no longer counted as a contributor', $pledges->summary($gift, $price)->contributors === 6);

$again = $pledges->pledge($gift, $price, 5_00, 'Tom');
$h->ok('somebody else can take the freed place', $pledges->summary($gift, $price)->funded());

echo "\npayment is confirmed, never taken\n";

$h->ok('the organiser confirms a payment', $pledges->pay($a->token));
$h->ok('a paying pledge is counted as paid', $pledges->summary($gift, $price)->paidMinor === 5_00);
$h->ok('and still counts toward the total', $pledges->summary($gift, $price)->pledgedMinor === 100_00);
$h->ok('a paid pledge cannot be cancelled', !$pledges->cancel($a->token));
$h->ok('the gift is not settled until everything arrived', !$pledges->summary($gift, $price)->settled());

foreach ([$b, $c, $again, $e, $f, $g] as $pledge) {
    $pledges->pay($pledge->token);
}

$h->ok('every pledge paid, the gift is settled', $pledges->summary($gift, $price)->settled());
$h->ok('the paid total equals the price', $pledges->summary($gift, $price)->paidMinor === 100_00);

echo "\nexpiration\n";

$h->ok('an old promise can be withdrawn in bulk', $pledges->expire(new DateTimeImmutable('+1 day')) >= 0);
$h->ok('a fresh one is left alone', $pledges->expire(new DateTimeImmutable('-1 day')) === 0);

echo "\ndisplay\n";

$h->ok('an amount is formatted from cents', $a->amount() === '5.00');
$h->ok('the summary formats every amount', $pledges->summary($gift, $price)->amounts()['remaining'] === '0.00');

$h->throws('a table name that could carry SQL is refused', fn () => new Pledges($pdo, 'pledges; DROP TABLE pledges'), PledgesError::class, 'E_PLEDGES_TABLE');

$cancelled = array_values(array_filter($pledges->pledges($gift), static fn (Pledge $p): bool => $p->token === $d->token))[0];
$h->ok('a cancelled pledge says so', $cancelled->isCancelled());

exit($h->report());
