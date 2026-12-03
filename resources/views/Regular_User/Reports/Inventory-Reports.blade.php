@extends('partials.user_account.user_sidebar_navbar')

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
                customers: "{{ route('regular.paid-invoices.customers') }}",
                agents: "{{ route('regular.paid-invoices.agents') }}",
                suppliers: "{{ route('regular.paid-invoices.suppliers') }}",
                data: "{{ route('regular.paid-invoices.data') }}",
                exportExcel: "{{ route('regular.paid-invoices.export-excel') }}"
            }
        };
    </script>
    <script src="{{ asset('js/paid-invoice-report.js') }}?v={{ time() }}"></script>
@endpush
