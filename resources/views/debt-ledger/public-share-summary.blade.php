<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $person['name'] ?? 'دفتر الديون' }} - {{ $store_name ?? 'دكتور بايك' }}</title>
    <style>
        :root { --primary:#6b65bd; --soft:#f1efff; --border:#d0d7e2; --text:#1a1a1a; --muted:#667085; --taken:#1b8a4a; --given:#c62828; }
        * { box-sizing:border-box; }
        body { margin:0; padding:20px 12px; direction:rtl; color:var(--text); background:#f5f6f8; font-family:Tahoma,Arial,sans-serif; }
        .report { width:min(680px,100%); margin:auto; padding:22px 24px; background:#fff; border-radius:14px; box-shadow:0 4px 18px rgba(16,24,40,.08); }
        .header { direction:ltr; display:grid; grid-template-columns:130px 1fr 2fr; align-items:center; gap:16px; padding-bottom:10px; margin-bottom:16px; border-bottom:2px solid var(--primary); }
        .header h1 { direction:rtl; margin:0; color:var(--primary); font-size:21px; text-align:right; }
        .header img { width:auto; height:78px; object-fit:contain; border-radius:6px; }
        h2 { margin:10px 0 18px; text-align:center; font-size:18px; }
        .meta { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:7px 20px; }
        .meta p { margin:0; color:var(--muted); font-size:14px; } .meta strong { color:var(--text); }
        .summary { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:10px; margin:18px 0; padding:14px; background:var(--soft); border:1px solid rgba(107,101,189,.16); border-radius:9px; }
        .summary-item { padding:8px; text-align:center; } .summary-label { display:block; margin-bottom:5px; color:var(--muted); font-size:12px; } .summary-value { font-size:17px; font-weight:700; }
        .taken { color:var(--taken); font-weight:700; } .given { color:var(--given); font-weight:700; }
        .table-wrap { width:100%; overflow-x:auto; border:1px solid var(--border); border-radius:9px; }
        table { width:100%; min-width:560px; border-collapse:collapse; font-size:12px; }
        th,td { padding:7px 5px; border-bottom:1px solid var(--border); border-left:1px solid var(--border); text-align:right; white-space:nowrap; }
        th:last-child,td:last-child { border-left:0; } tr:last-child td { border-bottom:0; } th { color:#fff; background:var(--primary); text-align:center; }
        tbody tr:nth-child(even) { background:#f8faff; } .num { direction:ltr; text-align:center; } .note { width:40%; white-space:normal; line-height:1.45; } .empty { padding:28px; color:var(--muted); text-align:center; }
        @media(max-width:640px) { body{padding:0}.report{min-height:100vh;padding:18px 12px;border-radius:0;box-shadow:none}.header{grid-template-columns:85px 1fr}.header .header-space{display:none}.header h1{font-size:16px}.header img{height:54px}.meta{grid-template-columns:1fr}.summary{grid-template-columns:1fr;gap:2px}.summary-item{display:flex;align-items:center;justify-content:space-between;padding:6px;text-align:right}.summary-label{margin:0}.summary-value{font-size:15px} }
    </style>
</head>
<body>
<main class="report">
    <header class="header">@if(($store_logo ?? asset('appImages/logo.jpg')) !== '')<img src="{{ $store_logo ?? asset('appImages/logo.jpg') }}" alt="{{ $store_name ?? 'دكتور بايك' }}">@endif<span class="header-space"></span><h1>{{ $store_name ?? 'دكتور بايك' }} - تقرير دفتر الديون</h1></header>
    <h2>كشف حساب</h2>
    <section class="meta">
        <p><strong>الاسم:</strong> {{ $person['name'] ?? '—' }}</p><p><strong>الهاتف:</strong> {{ $person['phone'] ?? '—' }}</p>
        <p><strong>الفترة:</strong> {{ $period_label ?? 'جميع المعاملات' }}</p><p><strong>تاريخ الإنشاء:</strong> {{ now()->format('Y-m-d H:i') }}</p>
        <p><strong>عدد المعاملات:</strong> {{ $transactions->count() }}</p>
    </section>
    <section class="summary">
        <div class="summary-item"><span class="summary-label">إجمالي {{ $taken_label ?? 'أخذت' }}</span><span class="summary-value taken">{{ number_format($total_taken,2) }} {{ $currency ?? 'شيكل' }}</span></div>
        <div class="summary-item"><span class="summary-label">إجمالي {{ $given_label ?? 'أعطيت' }}</span><span class="summary-value given">{{ number_format($total_given,2) }} {{ $currency ?? 'شيكل' }}</span></div>
        <div class="summary-item"><span class="summary-label">الرصيد النهائي</span><span class="summary-value {{ $balance > 0 ? 'given' : 'taken' }}">{{ \App\Services\DebtAccountStatementService::balanceLabel($balance) }} {{ number_format(abs($balance),2) }} {{ $currency ?? 'شيكل' }}</span></div>
    </section>
    @if($transactions->isEmpty())<div class="empty">لا توجد معاملات</div>@else
    <div class="table-wrap"><table><thead><tr><th>التاريخ</th><th>البيان</th><th class="num">المبلغ</th><th class="num">الرصيد</th></tr></thead><tbody>
    @foreach($transactions as $index => $transaction)
        <tr><td class="num">{{ $transaction->transaction_date }}</td><td class="note">{{ $transaction->entry_label }} {{ $transaction->source_label ?? '' }} {{ $transaction->note ?? '' }}</td>
            <td class="num {{ $transaction->entry_kind === 'receipt' ? 'taken' : ($transaction->entry_kind === 'payment' ? 'given' : '') }}"><span dir="ltr">{{ $transaction->amount_prefix }}{{ number_format($transaction->amount,2) }} {{ $currency ?? 'شيكل' }}</span></td>
            <td class="num {{ $transaction->balance_after > 0 ? 'given' : 'taken' }}">{{ \App\Services\DebtAccountStatementService::balanceLabel($transaction->balance_after) }} {{ number_format(abs($transaction->balance_after),2) }} {{ $currency ?? 'شيكل' }}</td></tr>
    @endforeach
    </tbody></table></div>@endif
</main>
</body>
</html>
