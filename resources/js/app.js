require('./bootstrap');

// Livewire 3 loads Alpine itself (window.Alpine): starting a second copy here breaks both.
// livewire-sortable was for Livewire 2 (it needs window.Livewire at import time) and is not used.
