<?php

declare(strict_types=1);

namespace App\Rest;

use App\Alarms\AlarmStore;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * REST surface for the alarms: GET /alarms and POST /alarms/tick.
 *
 * The tools (`alarm_set`, `alarm_list`, `alarm_cancel`) are the model-facing
 * half of the family; this is the system-facing half. `GET /alarms` is an
 * operator's glance at the clock — the same listing the tool returns, on
 * the same store. `POST /alarms/tick` is the harness's verb: the beat
 * engine calls it once per cycle, exactly as it polls the message outbox,
 * and every due alarm fires into its conversation there.
 *
 * The tick is deliberately REST-only — there is no tool for it, and that is
 * a design decision, not an omission. A caller that could tick the clock
 * would be a caller deciding when its own obligations come due, which is
 * the one thing an alarm exists to decide for it; the moment belongs to the
 * harness, which is the only participant with a real clock and no stake in
 * what fires.
 *
 * Like the whole REST surface, pre-authenticated by its caller.
 */
final class AlarmsRestController
{
    public function __construct(
        private readonly AlarmStore $store,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * GET /alarms — every alarm, active first in firing order.
     */
    public function list(): JsonResponse
    {
        return new JsonResponse($this->store->listing());
    }

    /**
     * POST /alarms/tick — fire every due alarm, return what fired. An
     * empty sweep is the common case and a 200, not an error: "nothing due"
     * is the clock's steady state.
     */
    public function tick(): JsonResponse
    {
        return new JsonResponse($this->store->tick($this->clock->now()));
    }
}
