<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('fatture.*') ? 'active' : '' }}" href="{{ route('fatture.index') }}">Emesse</a></li>
    <li class="nav-item"><a class="nav-link {{ request()->routeIs('fatture-ricevute.*') ? 'active' : '' }}" href="{{ route('fatture-ricevute.index') }}">Ricevute</a></li>
</ul>
