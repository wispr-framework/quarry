<?php

declare(strict_types=1);

/**
 * Quarry: explicit loading, one query per relation, and refusals that name the
 * cause. The query counter is the point: `with()` must not become N+1.
 *
 * Run: php8.6 packages/quarry/tests/quarry.php
 */

use Wispr\Quarry\BelongsTo;
use Wispr\Quarry\Column;
use Wispr\Quarry\Entity;
use Wispr\Quarry\HasMany;
use Wispr\Quarry\Id;
use Wispr\Quarry\Metadata;
use Wispr\Quarry\OrmError;
use Wispr\Quarry\Repository;

require __DIR__ . '/bootstrap.php';

#[Entity('events')]
final readonly class Event
{
    public function __construct(
        #[Id] public int $id,
        public string $name,
        /** @var list<Gift> */
        #[HasMany(Gift::class, 'event_id')] public array $gifts = [],
    ) {
    }
}

#[Entity('gifts')]
final readonly class Gift
{
    public function __construct(
        #[Id] public int $id,
        public string $name,
        #[Column('price_cents')] public int $priceCents = 0,
        #[Column('event_id')] public ?int $eventId = null,
        #[BelongsTo(Event::class, 'event_id')] public ?Event $event = null,
    ) {
    }
}

final class NotAnEntity
{
    public function __construct(public int $id = 0)
    {
    }
}

final class CountingPdo extends PDO
{
    public int $queries = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries++;

        return parent::prepare($query, $options);
    }
}

$h = new Harness();

// -------------------------------------------------------------- the fixture
$pdo = new CountingPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
$pdo->exec('CREATE TABLE gifts (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price_cents INTEGER NOT NULL, event_id INTEGER NULL)');

$events = new Repository($pdo, Event::class);
$gifts = new Repository($pdo, Gift::class);

$christmas = $events->insert(['name' => 'Christmas 2026']);
$birthday = $events->insert(['name' => 'Alice turns 40']);

$gifts->insert(['name' => 'Cast-iron pan', 'priceCents' => 4500, 'eventId' => $christmas]);
$gifts->insert(['name' => 'Wool scarf', 'priceCents' => 2900, 'eventId' => $birthday]);
$gifts->insert(['name' => 'Mystery box', 'priceCents' => 1000, 'eventId' => null]);

// --------------------------------------------------------------- reading
echo "reading\n";

$all = $gifts->all()->orderBy('id')->get();
$h->ok('three rows come back as objects', count($all) === 3 && $all[0] instanceof Gift);
$h->ok('property names are mapped to columns', $all[0]->priceCents === 4500);
$h->ok('a relation is null until it is asked for', $all[0]->event === null);
$h->ok('the foreign key stays visible', $all[0]->eventId === $christmas);
$h->ok('find() returns one entity', $gifts->find($christmas) instanceof Gift);
$h->ok('find() returns null when nothing matches', $gifts->find(999) === null);
$h->ok('where() filters on a property name', $gifts->query()->where('name', 'Wool scarf')->first()?->name === 'Wool scarf');
$h->ok('count() counts without hydrating', $gifts->query()->count() === 3);
$h->ok('orderBy desc works', $gifts->all()->orderBy('id', 'desc')->first()?->id === 3);
$h->ok('limit and offset work', count($gifts->all()->orderBy('id')->limit(1)->offset(1)->get()) === 1);

// ------------------------------------------------------------- relations
echo "\nrelations\n";

$pdo->queries = 0;
$withEvent = $gifts->all()->with('event')->orderBy('id')->get();
$h->ok('the relation is loaded as an object', $withEvent[0]->event instanceof Event);
$h->ok('the object carries its own values', $withEvent[1]->event?->name === 'Alice turns 40');
$h->ok('a null foreign key gives a null relation', $withEvent[2]->event === null);
$h->ok('with() costs one extra query, not one per row', $pdo->queries === 2);
$h->ok('reading the relation again queries nothing', (static function () use ($pdo, $withEvent): bool {
    $pdo->queries = 0;
    $name = $withEvent[0]->event?->name;

    return $pdo->queries === 0 && $name === 'Christmas 2026';
})());
$h->ok('the foreign key survives the rehydration', $withEvent[0]->eventId === $christmas);

// ----------------------------------------------------------------- writing
echo "\nwriting\n";

$updated = $gifts->update($christmas, ['name' => 'Cast-iron skillet']);
$h->ok('update() reports the rows it touched', $updated === 1);
$h->ok('the change is in the table', $gifts->find($christmas)?->name === 'Cast-iron skillet');
$h->ok('insert() returns the new id', $gifts->insert(['name' => 'Book', 'priceCents' => 1500]) > 3);
$h->ok('delete() removes one row', $gifts->delete(4) === 1 && $gifts->query()->count() === 3);

// ------------------------------------------------------- the other direction
echo "\nhasMany\n";

$empty = $events->insert(['name' => 'Nobody\'s event']);

$pdo->queries = 0;
$eventsWithGifts = $events->all()->with('gifts')->orderBy('id')->get();
$h->ok('hasMany comes back as an array', is_array($eventsWithGifts[0]->gifts));
$h->ok('the children are grouped by foreign key', count($eventsWithGifts[0]->gifts) === 1 && $eventsWithGifts[0]->gifts[0]->name === 'Cast-iron skillet');
$h->ok('a second parent gets its own children', $eventsWithGifts[1]->gifts[0]->name === 'Wool scarf');
$h->ok('a parent without children gets an empty array', $eventsWithGifts[2]->gifts === []);
$h->ok('hasMany costs one extra query for every parent', $pdo->queries === 2);

// ------------------------------------------------------------- transactions
echo "\ntransactions\n";

$before = $gifts->query()->count();

try {
    $gifts->transaction(function () use ($gifts): void {
        $gifts->insert(['name' => 'Ghost', 'priceCents' => 100]);
        throw new RuntimeException('boom');
    });
} catch (RuntimeException) {
    // expected
}

$h->ok('a failing transaction leaves nothing behind', $gifts->query()->count() === $before);

$written = $gifts->transaction(fn (): int => $gifts->insert(['name' => 'Kettle', 'priceCents' => 2000]));
$h->ok('a successful transaction commits', $written > 0);

$h->ok('a nested transaction rolls back only its own step', (static function () use ($gifts): bool {
    $start = $gifts->query()->count();

    $gifts->transaction(function () use ($gifts): void {
        $gifts->insert(['name' => 'Kept', 'priceCents' => 10]);

        try {
            $gifts->transaction(function () use ($gifts): void {
                $gifts->insert(['name' => 'Lost', 'priceCents' => 20]);
                throw new RuntimeException('inner');
            });
        } catch (RuntimeException) {
            // Swallowed on purpose: the outer work must survive.
        }
    });

    $names = array_map(static fn (object $gift): string => $gift->name, $gifts->all()->get());

    return $gifts->query()->count() === $start + 1
        && in_array('Kept', $names, true)
        && !in_array('Lost', $names, true);
})());

// --------------------------------------------------------------- bulk insert
echo "\nbulk insert\n";

$pdo->queries = 0;
$count = $gifts->insertMany([
    ['name' => 'Mug', 'priceCents' => 900, 'eventId' => null],
    ['name' => 'Torch', 'priceCents' => 1200, 'eventId' => null],
]);

$h->ok('insertMany writes every row', $count === 2);
$h->ok('in a single statement', $pdo->queries === 1);
$h->throws('rows with different columns are refused', fn () => $gifts->insertMany([['name' => 'a'], ['name' => 'b', 'priceCents' => 1]]), OrmError::class, 'E_ORM_UNEVEN_ROWS');

// ------------------------------------------------------------- insertWith
echo "\ninsertWith\n";

$before = $events->query()->count();
$wedding = $events->insertWith(['name' => 'Wedding'], [
    'gifts' => [
        ['name' => 'Plates', 'priceCents' => 3000, 'eventId' => null],
        ['name' => 'Glasses', 'priceCents' => 2000, 'eventId' => null],
    ],
]);

$h->ok('the parent id comes back', is_int($wedding) && $wedding > 0);
$h->ok('the parent was written', $events->query()->count() === $before + 1);

$loaded = $events->all()->with('gifts')->where('id', $wedding)->first();
$h->ok('the children were written', count($loaded->gifts) === 2);
$h->ok('and carry the foreign key the package filled', $loaded->gifts[0]->eventId === $wedding);

$countBefore = $gifts->query()->count();
$eventsBefore = $events->query()->count();

$h->throws(
    'a child that cannot be written rolls the parent back',
    fn () => $events->insertWith(['name' => 'Doomed'], ['gifts' => [['nonexistent' => 'x']]]),
    OrmError::class,
);

$h->ok('nothing survived the failed graph', $events->query()->count() === $eventsBefore && $gifts->query()->count() === $countBefore);

$h->throws(
    'a relation that is not HasMany is refused',
    fn () => $gifts->insertWith(['name' => 'Nope'], ['event' => [['name' => 'x']]]),
    OrmError::class,
    'E_ORM_UNKNOWN_RELATION',
);

// ---------------------------------------------------------------- refusals
echo "\nrefusals\n";

$h->throws('an unknown relation is refused', fn () => $gifts->all()->with('giftees'), OrmError::class, 'E_ORM_UNKNOWN_RELATION');
$h->throws('an unknown column is refused', fn () => $gifts->all()->where('nope', 1), OrmError::class, 'E_ORM_UNKNOWN_COLUMN');
$h->throws('a class without #[Entity] is refused', fn () => Metadata::of(NotAnEntity::class), OrmError::class, 'E_ORM_NOT_ENTITY');
$h->throws('a bad order direction is refused', fn () => $gifts->all()->orderBy('id', 'sideways'), OrmError::class, 'E_ORM_BAD_ORDER');

$h->ok('a table name is a plain identifier', Metadata::identifier('gifts_2026') === 'gifts_2026');
$h->throws('an identifier that could carry SQL is refused', fn () => Metadata::identifier('gifts; DROP TABLE gifts'), OrmError::class, 'E_ORM_BAD_IDENTIFIER');
$h->ok('a property name becomes a column name', Metadata::snake('priceCents') === 'price_cents');

exit($h->report());
