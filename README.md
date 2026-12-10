# wispr/quarry

An explicit data mapper: you take the blocks you need, and reading an object
never queries. No lazy loading, no identity map, no unit of work.

```php
#[Entity('gifts')]
final readonly class Gift
{
    public function __construct(
        #[Id] public int $id,
        public string $name,
        #[BelongsTo(Event::class, 'event_id')] public ?Event $event = null,
    ) {
    }
}

$gifts->all()->with('event')->limit(20)->get();   // two queries, not twenty-one
```

Requires PHP 8.6. Documentation:
<https://wispr-framework.github.io/reference/quarry.html>

MIT.
