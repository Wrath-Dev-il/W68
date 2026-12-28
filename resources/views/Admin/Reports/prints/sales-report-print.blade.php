<!doctype html>
<html>
<head>
    <meta charset="utf-8" />
    <title>Statement of Account</title>
    <style>
        @page {
            size: A4 portrait;
            margin: 10mm 12mm;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Courier New', Courier, monospace;
            font-size: 11px;
            color: #000;
            line-height: 1.25;
        }
        .page {
            position: relative;
            page-break-after: always;
            break-after: page;
            box-sizing: border-box;
        }
        .page.has-summary {
            padding-bottom: 22mm;
        }
        .page:last-child {
            page-break-after: auto;
            break-after: auto;
        }

        .company-header,
        .customer-box,
        .soa-footer,
        .payment-summary,
        .payment-instruction,
        table.soa-table tr {
            page-break-inside: avoid;
            break-inside: avoid;
        }

        /* Always pin payment summary & check instruction to bottom of its page */
        .soa-footer {
            position: absolute;
            left: 0;
            right: 0;
            bottom: 0;
        }

        .statement-table-wrapper {
            width: 100%;
        }

        /* Company Header */
        .company-header {
            text-align: center;
            font-weight: bold;
            margin-bottom: 4px;
            padding-bottom: 4px;
            border-bottom: 2px solid #000;
        }
        .company-header .company-name {
            font-size: 15px;
            text-transform: uppercase;
            letter-spacing: 0.8px;
        }
        .company-header .company-address {
            font-size: 12px;
            font-weight: normal;
            margin-top: 1px;
        }
        .company-header .company-contact {
            font-size: 11px;
            font-weight: normal;
            margin-top: 1px;
        }
        .company-header .statement-title {
            font-size: 13px;
            margin-top: 2px;
            text-transform: uppercase;
        }
        .company-header .soa-date {
            font-size: 11.5px;
            font-weight: normal;
            margin-top: 1px;
        }

        /* Date Range */
        .date-range {
            text-align: center;
            font-weight: bold;
            font-size: 12.5px;
            margin: 3px 0 5px 0;
        }

        /* Customer Box */
        .customer-box {
            border: 2px solid #000;
            padding: 5px 8px;
            margin-bottom: 5px;
            font-weight: bold;
            font-size: 12.5px;
            overflow-wrap: break-word;
            word-wrap: break-word;
        }
        .customer-box .customer-name {
            font-size: 12.5px;
            text-transform: uppercase;
        }
        .customer-box .customer-code {
            margin-top: 1px;
        }

        /* Table */
        table.soa-table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
            font-size: 11.5px;
        }
        table.soa-table thead {
            display: table-header-group;
        }
        table.soa-table thead th {
            border-bottom: 2px solid #000;
            border-top: 2px solid #000;
            padding: 4px 3px;
            text-align: left;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 11.5px;
            white-space: nowrap;
        }
        table.soa-table thead th.right {
            text-align: right;
        }
        table.soa-table tbody td {
            border-bottom: 1px solid #ccc;
            padding: 2.5px 3px;
            vertical-align: top;
            font-size: 11.5px;
            font-weight: bold;
            line-height: 1.25;
            overflow-wrap: break-word;
            word-wrap: break-word;
        }
        table.soa-table tbody td.date-cell {
            white-space: nowrap;
        }
        table.soa-table tbody td.right {
            text-align: right;
            font-family: 'Courier New', Courier, monospace;
            white-space: nowrap;
        }
        table.soa-table tbody td.mono {
            font-family: 'Courier New', Courier, monospace;
            overflow-wrap: anywhere;
            word-break: break-word;
        }
        table.soa-table th.col-remarks,
        table.soa-table td.col-remarks {
            padding-left: 10px;
            overflow-wrap: anywhere;
            word-break: break-word;
        }

        /* Payment Summary */
        .payment-summary {
            text-align: right;
            font-weight: bold;
            font-size: 13px;
            margin-top: 8px;
            padding-top: 5px;
            border-top: 1px solid #000;
        }
        .payment-summary .amount {
            font-size: 13px;
        }

        /* Payment Instruction Footer */
        .payment-instruction {
            text-align: center;
            font-weight: bold;
            font-size: 12.5px;
            margin-top: 6px;
            padding-top: 5px;
            border-top: 1px solid #000;
        }

        /* Page Footer */
        .page-footer {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            font-size: 11px;
            text-align: left;
            border-top: 1px solid #999;
            padding-top: 3px;
            margin-top: 6px;
        }
        .page-footer:empty {
            display: none;
        }
        .page-footer .page-number {
            float: right;
        }

        /* Generic helpers */
        .clearfix::after {
            content: '';
            display: table;
            clear: both;
        }


        /* Print-only editor. Changes are never submitted or saved. */
        #sales-report-print-document[contenteditable="true"] {
            outline: 2px dashed #2563eb;
            outline-offset: 6px;
            cursor: text;
        }
        #sales-report-print-document[contenteditable="true"]:focus {
            outline-color: #1d4ed8;
        }
        .edit-status {
            display: none;
            font-family: Arial, sans-serif;
            font-size: 12px;
            font-weight: 700;
            color: #92400e;
        }
        body.edit-mode .edit-status { display: inline; }

        @media screen {
            body {
                background: #f1f5f9;
                padding: 16px 16px 82px;
            }
            .page {
                background: #fff;
                max-width: 210mm;
                min-height: 297mm;
                margin: 0 auto 20px;
                padding: 10mm 12mm;
                border: 1px solid #cbd5e1;
                box-shadow: 0 2px 8px rgba(15, 23, 42, 0.08);
            }
            .page.has-summary {
                padding-bottom: 32mm;
            }
            .page.has-summary .soa-footer {
                left: 12mm;
                right: 12mm;
                bottom: 10mm;
            }
            body.is-exporting-pdf {
                background: #fff !important;
                padding: 0 !important;
            }
            body.is-exporting-pdf .page {
                max-width: none !important;
                min-height: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
                border: none !important;
                box-shadow: none !important;
            }
            body.is-exporting-pdf .page.has-summary {
                min-height: 274mm !important;
                padding-bottom: 22mm !important;
            }
            body.is-exporting-pdf .page.has-summary .soa-footer {
                left: 0 !important;
                right: 0 !important;
                bottom: 0 !important;
            }
        }
        @media print {
            body {
                background: #fff !important;
                padding: 0 !important;
            }
            .no-print { display: none !important; }
            #sales-report-print-document,
            #sales-report-print-document[contenteditable="true"] {
                outline: none !important;
            }
            .page {
                background: #fff !important;
                max-width: none !important;
                margin: 0 !important;
                padding: 0 !important;
                border: none !important;
                box-shadow: none !important;
                page-break-after: always !important;
                break-after: page !important;
            }
            .page.has-summary {
                position: relative !important;
                min-height: 274mm !important;
                min-height: 99vh !important;
                padding-bottom: 22mm !important;
            }
            .page.has-summary .soa-footer {
                position: absolute !important;
                left: 0 !important;
                right: 0 !important;
                bottom: 0 !important;
            }
            .page:last-child {
                page-break-after: auto !important;
                break-after: auto !important;
            }
        }
    </style>
</head>
<body>
    @include('partials.global.w68-loader')


<main id="sales-report-print-document">
@foreach($pages as $page)
    <div class="page{{ !empty($page['show_payment_summary']) ? ' has-summary' : '' }}">
        <!-- Company Header -->
        <div class="company-header">
            <div class="company-name">W68 Autoparts &amp; Service Center</div>
            <div class="company-address">48 Timothy St. Multinational Village Parañaque City</div>
            <div class="company-contact">Tel. Nos. 8553-9092 / 8829-0480 Mobile No. 0917-3239-605 Mobile/Viber. 0949-881</div>
            <div class="statement-title">STATEMENT OF ACCOUNT</div>
            <div class="soa-date">{{ date('F d, Y') }}</div>
        </div>

        <!-- Date Range -->
        <div class="date-range">{{ $dateRangeLabel }}</div>

        <!-- Customer Box (shown only on first page of each customer) -->
        @if($page['show_customer_box'])
            <div class="customer-box">
                <div class="customer-name">{{ $page['customer']['name'] }}</div>
                <div>{{ $page['customer']['address'] }}</div>
                <div class="customer-code">{{ str_pad($page['customer']['id'], 8, '0', STR_PAD_LEFT) }}</div>
            </div>
        @endif

        <!-- Transactions Table -->
        <div class="statement-table-wrapper">
        <table class="soa-table">
            <thead>
                <tr>
                    <th style="width: 10.5%;">Date</th>
                    <th style="width: 19%;">Invoice No.</th>
                    <th style="width: 13.5%;" class="right">Debits</th>
                    <th style="width: 13.5%;" class="right">Credits</th>
                    <th style="width: 13.5%;" class="right">Balance</th>
                    <th style="width: 30%;" class="col-remarks">Remarks</th>
                </tr>
            </thead>
            <tbody>
                @foreach($page['rows'] as $row)
                    <tr>
                        <td class="date-cell">{{ $row['date'] ? \Carbon\Carbon::parse($row['date'])->format('d-M-y') : '' }}</td>
                        <td class="mono">{{ $row['invoice_no'] }}</td>
                        <td class="right">{{ $row['debits'] > 0 ? number_format($row['debits'], 2) : '' }}</td>
                        <td class="right">{{ $row['credits'] > 0 ? number_format($row['credits'], 2) : '' }}</td>
                        <td class="right">{{ number_format($row['balance'], 2) }}</td>
                        <td class="col-remarks">{{ $row['remarks'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>

        <!-- Payment Summary (shown only on last page of each customer) -->
        @if($page['show_payment_summary'])
            <div class="soa-footer">
                <div class="payment-summary">
                    Please pay this amount &nbsp;&nbsp;&nbsp;&nbsp;
                    <span class="amount">{{ number_format($page['total_balance'], 2) }}</span>
                </div>

                <div class="payment-instruction">
                    Please make check payable only to<br>
                    <strong>W68 AUTOPARTS &amp; SERVICE CENTER</strong>
                </div>
            </div>
        @endif

        <!-- Page Footer -->
        <div class="page-footer"></div>
    </div>
@endforeach
</main>

<div class="no-print" style="position:fixed;bottom:0;left:0;right:0;background:#fff;border-top:2px solid #800000;padding:10px 20px;display:flex;justify-content:center;align-items:center;gap:12px;z-index:9999;flex-wrap:wrap;font-family:Arial,sans-serif;">
    <button id="edit-print-btn" type="button" onclick="toggleEditMode()" style="padding:10px 24px;background:#0f766e;border:none;border-radius:10px;font-size:12px;font-weight:bold;color:#fff;cursor:pointer;">Edit Print</button>
    <button id="reset-print-btn" type="button" onclick="resetPrint()" style="padding:10px 24px;background:#fff7ed;border:1px solid #fdba74;border-radius:10px;font-size:12px;font-weight:bold;color:#9a3412;cursor:pointer;">Reset</button>
    <span class="edit-status">EDIT MODE ON — click any report text and type. Changes are print-only.</span>
    <button type="button" onclick="printReport()" style="padding:10px 24px;background:#800000;border:none;border-radius:10px;font-size:12px;font-weight:bold;color:#fff;cursor:pointer;">Print Report</button>
    <button id="export-pdf-btn" type="button" onclick="exportPdf()" style="padding:10px 24px;background:#1e40af;border:none;border-radius:10px;font-size:12px;font-weight:bold;color:#fff;cursor:pointer;">Export PDF</button>
    <button type="button" onclick="window.close()" style="padding:10px 24px;background:#fff;border:2px solid #e2e8f0;border-radius:10px;font-size:12px;font-weight:bold;color:#475569;cursor:pointer;">Close</button>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
    let originalReportHtml = '';
    let reportEditMode = false;

    function setEditMode(enabled) {
        const report = document.getElementById('sales-report-print-document');
        const btn = document.getElementById('edit-print-btn');
        reportEditMode = !!enabled;

        report.setAttribute('contenteditable', reportEditMode ? 'true' : 'false');
        report.setAttribute('spellcheck', 'false');
        document.body.classList.toggle('edit-mode', reportEditMode);

        if (btn) {
            btn.textContent = reportEditMode ? 'Finish Editing' : 'Edit Print';
            btn.style.background = reportEditMode ? '#b45309' : '#0f766e';
        }

        if (reportEditMode) {
            report.focus();
        } else if (document.activeElement === report) {
            report.blur();
        }
    }

    function toggleEditMode() {
        setEditMode(!reportEditMode);
    }

    function resetPrint() {
        const report = document.getElementById('sales-report-print-document');
        report.innerHTML = originalReportHtml;
        setEditMode(false);
    }

    function printReport() {
        const wasEditing = reportEditMode;
        setEditMode(false);
        window.print();
        if (wasEditing) {
            setEditMode(true);
        }
    }

    function insertPlainText(event) {
        if (!reportEditMode) return;
        event.preventDefault();
        const text = (event.clipboardData || window.clipboardData).getData('text/plain');
        const selection = window.getSelection();
        if (!selection || selection.rangeCount === 0) return;
        selection.deleteFromDocument();
        const range = selection.getRangeAt(0);
        const node = document.createTextNode(text);
        range.insertNode(node);
        range.setStartAfter(node);
        range.collapse(true);
        selection.removeAllRanges();
        selection.addRange(range);
    }

    window.onload = function () {
        const report = document.getElementById('sales-report-print-document');
        originalReportHtml = report.innerHTML;
        report.addEventListener('paste', insertPlainText);
        setEditMode(false);
    };

    function exportPdf() {
        const btn = document.getElementById('export-pdf-btn');
        const wasEditing = reportEditMode;
        const report = document.getElementById('sales-report-print-document');
        setEditMode(false);
        btn.textContent = 'Generating PDF...';
        btn.disabled = true;

        if (typeof html2pdf !== 'function') {
            btn.textContent = 'Export PDF';
            btn.disabled = false;
            if (wasEditing) setEditMode(true);
            alert('PDF library could not be loaded. You can still use Print Report and choose Save as PDF.');
            return;
        }

        document.body.classList.add('is-exporting-pdf');

        const options = {
            margin: [10, 12, 10, 12],
            filename: 'statement-of-account.pdf',
            image: { type: 'jpeg', quality: 0.98 },
            html2canvas: { scale: 2, useCORS: true },
            jsPDF: { unit: 'mm', format: 'a4', orientation: 'portrait' },
            pagebreak: { mode: ['css', 'legacy'], after: '.page:not(:last-child)' }
        };

        const finishPdfExport = function () {
            document.body.classList.remove('is-exporting-pdf');
            btn.textContent = 'Export PDF';
            btn.disabled = false;
            if (wasEditing) setEditMode(true);
        };

        html2pdf().set(options).from(report).save().then(finishPdfExport).catch(finishPdfExport);
    }
</script>

</body>
</html>
