{{-- The styles of the forms under a document its secure link opens (Doc 16
     Phase G2's answers and comments - respond - and Doc 20 Phase G3a's
     payment form - pay), once for both. --}}
<style>
    .respond { display: grid; gap: 12px; max-width: 820px; margin: 16px auto 0; }
    .respond__box { padding: 24px 40px; border-radius: 8px; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .08); }
    .respond__box h2 { margin: 0 0 4px; font-size: 16px; }
    .respond__lead { margin: 0 0 14px; color: #6b7280; font-size: 13px; }
    .respond__note { margin: 0; padding: 12px 16px; border-radius: 8px; background: #fff; font-size: 14px; }
    .respond__note--done { background: #ecfdf3; color: #166534; }
    .respond__note--error { background: #fef2f2; color: #991b1b; }
    .respond form { display: grid; gap: 10px; margin: 0; }
    .respond label { display: grid; gap: 4px; font-size: 13px; font-weight: 600; }
    .respond input, .respond textarea { padding: 9px 12px; border: 1px solid #d1d5db; border-radius: 6px; font: inherit; font-weight: 400; }
    .respond textarea { min-height: 72px; resize: vertical; }
    .respond button { justify-self: start; padding: 9px 16px; border: 0; border-radius: 6px; background: var(--accent); color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
    .respond button.respond__decline { background: #fff; border: 1px solid #d1d5db; color: #374151; }
    .respond details { margin-top: 12px; }
    .respond summary { cursor: pointer; font-size: 13px; font-weight: 600; color: #6b7280; }
    .respond details form { margin-top: 10px; }
    .respond__comment { margin: 0 0 12px; padding: 10px 14px; border-radius: 6px; background: #f3f4f6; font-size: 14px; }
    .respond__comment p { margin: 0 0 4px; white-space: pre-line; }
    .respond__comment span { color: #6b7280; font-size: 12px; }
    /* Doc 20 Phase G3a: the payment form's accounts and its two fields a row. */
    .respond select { padding: 9px 12px; border: 1px solid #d1d5db; border-radius: 6px; background: #fff; font: inherit; font-weight: 400; }
    .respond__pair { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .respond__due { margin: 0 0 14px; font-size: 22px; font-weight: 700; }
    .respond__account { margin: 0 0 10px; padding: 10px 14px; border-radius: 6px; background: #f3f4f6; font-size: 13px; }
    .respond__account strong { display: block; margin-bottom: 2px; font-size: 14px; }
    .respond__account p { margin: 0; white-space: pre-line; }
    @media (max-width: 640px) {
        .respond__box { padding: 20px; }
        .respond__pair { grid-template-columns: 1fr; }
    }
</style>
