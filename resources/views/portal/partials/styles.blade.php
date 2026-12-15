{{-- The customer portal's look (Doc 20 Phase H1): a document page's calm
     cards, one column, and rows that stack on a phone. --}}
<style>
    *, *::before, *::after { box-sizing: border-box; }
    body { margin: 0; background: #eef0f3; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #1f2937; font-size: 14px; line-height: 1.5; }
    .portal { max-width: 860px; margin: 0 auto; padding: 24px 16px 40px; }
    .card { background: #fff; border-radius: 8px; box-shadow: 0 1px 4px rgba(0, 0, 0, .08); padding: 20px; margin-bottom: 16px; }
    .muted { color: #6b7280; font-size: 13px; }
    .num { font-variant-numeric: tabular-nums; white-space: nowrap; }
    h2 { margin: 28px 0 12px; font-size: 16px; }

    .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; flex-wrap: wrap; }
    .head__business { display: flex; gap: 14px; align-items: flex-start; }
    .head__logo { max-width: 120px; max-height: 60px; object-fit: contain; }
    .head__name { font-size: 18px; font-weight: 600; }
    .head__customer { text-align: right; }
    .head__who { font-size: 16px; font-weight: 600; }

    .summary { border-left: 4px solid #9ca3af; font-size: 15px; }
    .summary .muted { margin-top: 6px; }
    .summary--ok { border-left-color: #16a34a; }
    .summary--warn { border-left-color: #d97706; }
    .summary--bad { border-left-color: #dc2626; }

    .badge { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 12px; font-weight: 600; white-space: nowrap; background: #f3f4f6; color: #4b5563; }
    .badge--ok { background: #dcfce7; color: #166534; }
    .badge--warn { background: #fef3c7; color: #92400e; }
    .badge--bad { background: #fee2e2; color: #991b1b; }

    .subscription__head { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; }
    .subscription__plan { font-size: 16px; font-weight: 600; }
    .subscription__note { margin: 12px 0 0; padding: 8px 12px; border-radius: 6px; background: #f9fafb; }
    .subscription__note--bad { background: #fef2f2; color: #991b1b; }
    .subscription__note--warn { background: #fffbeb; color: #92400e; }
    .subscription__charges { margin: 12px 0 0; font-weight: 600; }
    .subscription__pdf { display: inline-block; margin-top: 14px; color: #2563eb; font-weight: 600; text-decoration: none; }
    .subscription__pdf:hover { text-decoration: underline; }

    .said { margin: 14px 0 0; padding: 8px 12px; border-radius: 6px; }
    .said--done { background: #f0fdf4; color: #166534; }
    .said--refused { background: #fffbeb; color: #92400e; }
    .ask { margin: 14px 0 0; padding: 12px 14px; border: 1px solid #e5e7eb; border-radius: 8px; background: #f9fafb; }
    .ask__words { margin: 0 0 10px; }
    .ask__row { display: flex; align-items: flex-end; gap: 10px; flex-wrap: wrap; }
    .ask__name { display: flex; flex-direction: column; gap: 4px; flex: 1 1 200px; }
    .ask__name input { font: inherit; padding: 7px 10px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; }
    .ask__go { font: inherit; font-weight: 600; padding: 8px 18px; border: 1px solid #2563eb; border-radius: 6px; background: #2563eb; color: #fff; cursor: pointer; }
    .ask__go--quiet { background: #fff; color: #374151; border-color: #d1d5db; }
    .ask__go--danger { background: #dc2626; border-color: #dc2626; }
    .ask__check { display: flex; align-items: center; gap: 6px; padding: 8px 0; white-space: nowrap; }

    .lines { width: 100%; border-collapse: collapse; margin-top: 12px; }
    .lines td { padding: 8px 0; border-top: 1px solid #f0f1f3; vertical-align: top; }
    .lines td.num { text-align: right; padding-left: 16px; }

    .dates { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin: 14px 0 0; }
    .dates dt { color: #6b7280; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; }
    .dates dd { margin: 2px 0 0; }

    .invoices { padding: 4px 20px; }
    .invoice { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1fr) minmax(0, 1fr) 7.5rem; gap: 12px; align-items: center; padding: 14px 0; border-top: 1px solid #f0f1f3; color: inherit; text-decoration: none; }
    .invoice:first-child { border-top: 0; }
    .invoice:hover .invoice__go { text-decoration: underline; }
    .invoice__number { font-weight: 600; }
    .invoice__money { text-align: right; }
    .invoice__go { color: #2563eb; font-weight: 600; white-space: nowrap; text-align: right; }
    .invoices__more { padding: 12px 0; border-top: 1px solid #f0f1f3; }

    .foot { text-align: center; margin-top: 28px; }
    .foot div { margin-top: 6px; color: #9ca3af; font-size: 12px; }

    @media (max-width: 600px) {
        .head__customer { text-align: left; }
        .invoice { grid-template-columns: 1fr auto; }
        .invoice__state { text-align: left; }
    }
</style>
