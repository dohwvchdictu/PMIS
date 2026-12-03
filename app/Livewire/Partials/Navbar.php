<?php

namespace App\Livewire\Partials;

use App\Support\EmployeePhoto;
use Livewire\Component;

class Navbar extends Component
{
    public $user;
    public $userPhoto;

    public function mount()
    {
        $this->user = session('user');

        // Read the photo that was cached at login from disk. This used to call
        // HRIS (and silently log in again with the stored password) on every
        // page render.
        $this->userPhoto = (is_array($this->user) ? EmployeePhoto::cachedUrl($this->user) : null)
            ?? asset('storage/employees/default.png');

        session(['user_photo' => $this->userPhoto]);
    }

    public function render()
    {
        return view('livewire.partials.navbar');
    }
}
