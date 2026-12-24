{{-- Link di pagamento appena generato, da copiare --}}
@if (session('payment_link'))
    <div class="alert alert-success">
        <div class="fw-semibold mb-2"><i class="bi bi-link-45deg me-1"></i>Link pagamento generato — invialo al socio:</div>
        <div class="input-group">
            <input type="text" class="form-control" id="paymentLinkInput" value="{{ session('payment_link') }}" readonly>
            <button class="btn btn-outline-secondary" type="button" id="copyPaymentLink"><i class="bi bi-clipboard me-1"></i>Copia</button>
        </div>
    </div>
@endif
