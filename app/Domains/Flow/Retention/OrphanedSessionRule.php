<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

/**
 * The provable kinds of orphaned root session, each an equality or an anti-join on a primary key.
 */
enum OrphanedSessionRule: string
{
    /** A root session with a contact and no assistant: a session with a contact always gets the current assistant, so its assistant was deleted. */
    case Contact = 'contact';

    /** A contactless root session with no assistant whose flow's draft names an assistant that no longer exists. */
    case DeletedFlow = 'deleted_flow';

    /** A contactless automation root run by an event about a contact that no longer exists. */
    case DeletedContactRun = 'deleted_contact_run';
}
