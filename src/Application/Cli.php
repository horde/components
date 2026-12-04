<?php

namespace Horde\Components\Application;

use Horde\Cli\Cli as HordeCli;

class Cli
{
    public function __construct(
        private HordeCli $cli = new HordeCli(),
    ) {}
}
