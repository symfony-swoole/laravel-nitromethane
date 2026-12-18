<?php

return ['default' => env('QUEUE_CONNECTION', 'sync'), 'connections' => ['sync' => ['driver' => 'sync'], 'nitro' => ['driver' => 'nitro']]];
