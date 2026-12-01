<?php

namespace ErnestDefoe\Gatehouse\Tests\integration;

use Flarum\Extend;
use Flarum\Testing\integration\TestCase;
use Illuminate\Contracts\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Test;

/**
 * Gatehouse's namespace was Ernestdefoe\Gatehouse\ before 1.5.1. A listener written for the old spelling of an event
 * still hears it exactly once, beside a listener on the new name.
 */
class OldEventNamesTest extends TestCase
{
    #[Test]
    public function each_event_is_heard_once_under_its_old_name_too(): void
    {
        $pairs = [
            [\ErnestDefoe\Gatehouse\Event\Approved::class, 'Ernestdefoe\\Gatehouse\\Event\\Approved'],
        ];
        $heard = [];
        $event = new Extend\Event();
        foreach ($pairs as [$current, $previous]) {
            $event->listen($current, function () use (&$heard, $current) {
                $heard[$current][] = 'new';
            });
            $event->listen($previous, function (object $e) use (&$heard, $current) {
                $heard[$current][] = $e::class === $current ? 'old' : 'wrong object';
            });
        }
        $this->extend($event);
        $this->extension('ernestdefoe-gatehouse');

        $events = $this->app()->getContainer()->make(Dispatcher::class);
        foreach ($pairs as [$current]) {
            $events->dispatch((new \ReflectionClass($current))->newInstanceWithoutConstructor());
            $this->assertEqualsCanonicalizing(['new', 'old'], $heard[$current] ?? [], $current);
        }
    }
}
