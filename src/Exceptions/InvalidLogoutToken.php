<?php

namespace NothingToDo\HubClient\Exceptions;

use RuntimeException;

/** The `logout_token` of a back-channel logout request is not one the hub sent (see LogoutTokenVerifier). */
class InvalidLogoutToken extends RuntimeException {}
