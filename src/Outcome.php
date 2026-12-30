<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
enum Outcome
{
    case Succeeds;
    case SucceedsButLosesResponse;
    case Declines;
    case RequiresAction;
    case StaysProcessing;
    case StaysPending;
    case IsRejected;
    case LosesConnection;
    case IsRateLimited;
    case HasServerError;
    case WorksButHasServerError;
}
