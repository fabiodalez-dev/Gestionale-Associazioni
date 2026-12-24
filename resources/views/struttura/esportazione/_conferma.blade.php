{{-- Password e codice, chiesti ogni volta. $id distingue i moduli della pagina. --}}
<div class="row g-2">
    <div class="col-md-6"><label class="form-label" for="password-{{ $id }}">La tua password</label><input type="password" class="form-control" id="password-{{ $id }}" name="password" required autocomplete="current-password"></div>
    <div class="col-md-6"><label class="form-label" for="codice-{{ $id }}">Codice dell'app di verifica</label><input type="text" class="form-control" id="codice-{{ $id }}" name="codice" required inputmode="numeric" autocomplete="one-time-code" maxlength="10"></div>
</div>
