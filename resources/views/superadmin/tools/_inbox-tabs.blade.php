{{-- Tab Tools › Inbox. $active: inbox | agent --}}
<ul class="nav nav-tabs mb-3">
    <li class="nav-item">
        <a class="nav-link {{ $active === 'inbox' ? 'active' : '' }}" href="{{ route('superadmin.tools.inbox.index') }}"><i class="ri-inbox-line"></i> Percakapan</a>
    </li>
    <li class="nav-item">
        <a class="nav-link {{ $active === 'agent' ? 'active' : '' }}" href="{{ route('superadmin.tools.inbox.agent.index') }}"><i class="ri-robot-2-line"></i> Agent Bizbos</a>
    </li>
</ul>
