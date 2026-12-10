@php
    $vatNumber = business_vat_number();
    $companyReg = business_company_reg();
@endphp
@if($vatNumber !== '' || $companyReg !== '')
<p class="{{ $class ?? 'small mb-0' }}">
    @if($vatNumber !== '')<span class="d-block">VAT No: {{ $vatNumber }}</span>@endif
    @if($companyReg !== '')<span class="d-block">Reg No: {{ $companyReg }}</span>@endif
</p>
@endif
