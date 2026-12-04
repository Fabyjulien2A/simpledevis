<?php

namespace App\Services\SuperPdp;

use RuntimeException;

/** The local configuration or binding does not match the required SUPER PDP scope. */
final class SuperPdpScopeMismatch extends RuntimeException {}
