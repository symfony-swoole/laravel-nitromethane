<?php

namespace App\Livewire;

use Livewire\Component;
use Nitromethane\Coroutine\Co;

class Greeting extends Component
{
    public string $name = '';

    public function mount(string $name, float $sleep = 0): void
    {
        $this->name = $name;
        Co::sleep($sleep);
    }

    public function render()
    {
        return view('livewire.greeting');
    }
}
