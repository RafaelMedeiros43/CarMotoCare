<?php

use Illuminate\Support\Facades\Broadcast;

/*
| Private WebSocket channels (docs/api/eapi-web.yaml, description; docs/mqtt/mqtt-contract.md, section 5).
| POST /broadcasting/auth runs these checks; $user is the user of the JWT (see AuthenticateJwt).
*/

// New alerts of a user: only that user may subscribe.
Broadcast::channel('users.{userId}', fn ($user, string $userId) => $user->id === $userId);
