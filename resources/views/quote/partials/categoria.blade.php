{{-- Categoria della quota quando non è la quota associativa (modalità ASD/SSD) --}}
@if ($quota->categoria !== \App\Models\Quota::CATEGORIA_ASSOCIATIVA)
    <span class="badge bg-light text-dark border ms-1" data-categoria-quota="{{ $quota->categoria }}">{{ \App\Models\Quota::CATEGORIE[$quota->categoria] ?? $quota->categoria }}</span>
@endif
