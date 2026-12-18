<?php

namespace App\Mcp\Tools;

use RuntimeException;

/** A refusal the agent may read (bad input, out of range), unlike an internal failure. */
final class ToolRefusal extends RuntimeException {}
