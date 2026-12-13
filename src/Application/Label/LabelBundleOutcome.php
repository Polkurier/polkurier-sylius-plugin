<?php

declare(strict_types=1);

namespace Polkurier\SyliusPlugin\Application\Label;

/**
 * Outcome of one admin request for the combined label of several created orders (ADR-0028 K14, FetchLabelBundle).
 *
 * Mirrors LabelFetchOutcome: the bundle succeeds or fails as a whole (invariant 5).
 *
 * @internal
 */
enum LabelBundleOutcome: string
{
    /** The merged PDF is in the report, to be sent to the admin as it is. */
    case Fetched = 'fetched';

    /** The service refused: none of the numbers had a label it could serve ("no labels to fetch"). */
    case Unavailable = 'unavailable';

    /** A carrier is set to another format than PDF on the Polkurier account. */
    case UnsupportedFormat = 'unsupported_format';

    /** The call failed (rate limit, authentication, network, 5xx, malformed file), or a profile no longer matches. */
    case Failed = 'failed';

    /** Refused before calling or recording anything (Conflict: after the call, without the file); see LabelBundleRefusal. */
    case Refused = 'refused';
}
