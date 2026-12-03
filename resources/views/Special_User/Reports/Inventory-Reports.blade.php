@extends('partials.special_user.special_sidebar_navbar')

@section('inventory_reports_content')
@include('partials.reports.paid-invoice-report-shared')
@endsection

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/paid-invoice-report.css') }}?v={{ time() }}">
@endpush

@push('scripts')
    <script>
        window.paidInvoiceReportConfig = {
            csrfToken: "{{ csrf_token() }}",
            routes: {
                customers: "{{ route('special.paid-invoices.customers') }}",
                agents: "{{ route('special.paid-invoices.agents') }}",
                suppliers: "{{ route('special.paid-invoices.suppliers') }}",
                data: "{{ route('special.paid-invoices.data') }}",
                exportExcel: "{{ route('special.paid-invoices.export-excel') }}"
            }
        };
    </script>
    <script src="{{ asset('js/paid-invoice-report.js') }}?v={{ time() }}"></script>
@endpush
