<?php

namespace App\Clients\DockerApi;

/**
 * What this API asks mailcow's process manager (`mailcow-pm`, mailcow 2026-12) to do in the
 * container of a service, through dockerapi's exec command `pm`: report its status, read the
 * settings again, or run its jobs now.
 *
 * dockerapi knows a fourth task, `call`, which runs a command the service defines with arguments
 * from the caller. It has no case here on purpose (specs/015-mailcow-2026-12/tasks.md): the client
 * builds the request from these cases alone, so `call` cannot be sent.
 */
enum ProcessManagerTask: string
{
    case Status = 'status';
    case Reload = 'reload';
    case Run = 'run';
}
