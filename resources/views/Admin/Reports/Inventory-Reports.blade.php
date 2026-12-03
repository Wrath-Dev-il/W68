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
                customers: "{{ route('admin.paid-invoices.customers') }}",
                agents: "{{ route('admin.paid-invoices.agents') }}",
                suppliers: "{{ route('admin.paid-invoices.suppliers') }}",
                data: "{{ route('admin.paid-invoices.data') }}",
                exportExcel: "{{ route('admin.paid-invoices.export-excel') }}"
            }
        };
    </script>
    <script src="{{ asset('js/paid-invoice-report.js') }}?v={{ time() }}"></script>
@endpush

@include('partials.admin.admin_sidebar_navbar')
