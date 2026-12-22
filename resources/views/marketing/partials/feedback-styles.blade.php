{{-- The feedback page's own styles (Doc 21 Phase I1a), in the look of the
     unsubscribe and confirmation pages. --}}
<style>
    body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 16px; box-sizing: border-box; background: #eef0f3; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #1f2937; }
    .card { max-width: 540px; width: 100%; padding: 32px; border-radius: 8px; background: #fff; box-shadow: 0 1px 4px rgba(0, 0, 0, .08); box-sizing: border-box; }
    .done { text-align: center; }
    h1 { margin: 0 0 12px; font-size: 20px; line-height: 1.3; }
    p { margin: 0 0 12px; color: #4b5563; font-size: 15px; line-height: 1.6; overflow-wrap: anywhere; }
    .about { padding: 10px 14px; border-left: 3px solid #d1d5db; color: #1f2937; font-weight: 600; }
    .small, small { font-size: 13px; color: #6b7280; }
    .error { margin-bottom: 16px; padding: 10px 14px; border-radius: 6px; background: #fef2f2; }
    .error p { margin: 0; color: #b91c1c; font-size: 14px; }
    fieldset { min-width: 0; margin: 0 0 20px; padding: 0; border: 0; }
    legend, .field label { display: block; margin: 0 0 8px; padding: 0; font-size: 15px; font-weight: 600; line-height: 1.4; }
    .choices { display: grid; gap: 6px; }
    .choices label { position: relative; display: block; cursor: pointer; }
    .choices input { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: pointer; }
    .choices span { display: flex; align-items: center; justify-content: center; height: 100%; min-height: 42px; padding: 6px; border: 1px solid #d1d5db; border-radius: 6px; box-sizing: border-box; font-size: 14px; line-height: 1.3; text-align: center; }
    .choices label:hover span { border-color: #9ca3af; }
    .choices input:checked + span { border-color: #2563eb; background: #eff6ff; color: #1d4ed8; font-weight: 600; }
    .choices input:focus-visible + span { outline: 2px solid #2563eb; outline-offset: 2px; }
    .stars, .words { grid-template-columns: repeat(5, 1fr); }
    .numbers { grid-template-columns: repeat(11, 1fr); gap: 4px; }
    .numbers span { padding: 6px 0; }
    .yes-no { grid-template-columns: repeat(2, 1fr); max-width: 220px; }
    .stars .star { color: #d1d5db; font-size: 26px; line-height: 1; }
    .stars input:checked + .star { border-color: #f59e0b; background: #fffbeb; color: #f59e0b; font-weight: 400; }
    .stars label:has(~ label input:checked) .star { color: #f59e0b; }
    .ends { display: flex; justify-content: space-between; gap: 12px; margin: 6px 0 0; color: #6b7280; font-size: 12px; }
    .field { margin: 0 0 20px; }
    .field small { font-weight: 400; }
    .unseen { position: absolute; left: -9999px; }
    textarea, .field input { width: 100%; padding: 10px 12px; border: 1px solid #d1d5db; border-radius: 6px; box-sizing: border-box; color: inherit; font: inherit; font-size: 15px; resize: vertical; }
    textarea:focus, .field input:focus { border-color: #2563eb; outline: 2px solid #bfdbfe; }
    .anonymous { display: flex; gap: 10px; margin: 0 0 20px; padding: 12px 14px; border: 1px solid #e5e7eb; border-radius: 6px; cursor: pointer; font-size: 14px; }
    .anonymous input { flex: none; width: 16px; height: 16px; margin: 2px 0 0; }
    .anonymous small { display: block; margin-top: 2px; line-height: 1.5; }
    button { width: 100%; margin: 0 0 12px; padding: 12px 24px; border: 0; border-radius: 6px; background: #2563eb; color: #fff; font-size: 15px; font-weight: 600; cursor: pointer; }
    button:hover { background: #1d4ed8; }
    button:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
    .powered { margin: 20px 0 0; font-size: 12px; color: #9ca3af; text-align: center; }
    @media (max-width: 480px) {
        .card { padding: 24px 20px; }
        .words { grid-template-columns: 1fr; }
        .numbers { grid-template-columns: repeat(6, 1fr); }
    }
</style>
