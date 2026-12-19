<?php

declare(strict_types=1);

namespace A2aForge\Core;

/**
 * Native execution event kinds (E1, D7). Mirrors the A2A streaming response
 * variants; contains no host runtime event names. {@see Diagnostic} is the
 * internal-only exception: it carries host events with no native mapping
 * (metadata `raw_type`/`data`) so stores can persist them verbatim, and it
 * never renders as a wire frame.
 */
enum ExecutionEventType: string
{
    case StateChanged   = 'state_changed';
    case Message        = 'message';
    case ArtifactUpdate = 'artifact_update';
    case Working        = 'working';
    case Completed      = 'completed';
    case Failed         = 'failed';
    case Canceled       = 'canceled';
    case Diagnostic     = 'diagnostic';
}
