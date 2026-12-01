<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Generated\Data\EventDto;
use App\Http\Generated\Requests\ChangeEventRequest;
use App\Models\Event;
use Illuminate\Support\Arr;

// The parent below is generated. If PHP cannot find it, run `php artisan spec:build`.
class ChangeEventController extends \App\Http\Generated\Controllers\ChangeEventController
{
    public function routeAction(ChangeEventRequest $request, string $event): EventDto
    {
        $event = Event::findOrFail($event);

        // A JSON merge patch: `toArray()` holds only what the client sent, inside `schedule` too, so a key it left out
        // keeps its stored value. The contract nests `starts_at` and `capacity` under `schedule`; the table keeps them
        // as columns.
        $patch = $request->dto()->toArray();
        $event->update([...($patch['schedule'] ?? []), ...Arr::only($patch, ['title'])]);

        return EventDto::from($event->toArray());
    }
}
