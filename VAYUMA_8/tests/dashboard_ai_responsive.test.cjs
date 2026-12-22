const {test}=require('node:test'), assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const root=path.resolve(__dirname,'../vayuma'), read=f=>fs.readFileSync(path.join(root,f),'utf8');
test('free banner stacks with full-width copy and wrapping actions on mobile',()=>{
 // The banner renders through the UI kit; its responsive rules live in the component layer.
 const s=read('includes/subscription_banner.php'), css=read('frontend/css/brand-system.css');
 assert.match(s,/vayuma_trial_banner\(/);
 assert.match(css,/@media \(max-width: 767px\) \{\s*\.vy-trial \{ flex-wrap: wrap;/);assert.match(css,/\.vy-trial__actions \{ width: 100%; flex-wrap: wrap; \}/);
});
test('responsive navigation keeps compact workspace actions and one account-menu Staff Access entry',()=>{
 const css=read('frontend/css/user-menu.css'), menu=read('includes/header_user_menu.php'), layout=read('assets/css/dashboard-layout.css'),page=read('extension_dashboard.php');
 // 2026-12-19 Phase 3 removed the top-bar staff entry markup and CSS at source (not hidden).
 // 2026-12-22: the dropdown entry is unconditional for all accounts; the popover keeps
 // exactly one unlock-gated Staff Accounts link.
 assert.ok(!css.includes('.vy-staff-entry'), 'no orphaned staff-entry CSS');
 assert.ok(!menu.includes('vy-staff-entry'), 'no top-bar staff entry markup');
 assert.equal((menu.match(/href="onboarding\.php">Staff Access<\/a>/g) || []).length, 1, 'one Staff Access entry, in the dropdown');
 assert.ok((menu.match(/href="staff_accounts\.php"/g) || []).length === 1, 'one Staff Accounts entry');
 assert.match(layout,/padding-bottom:max\(96px/);assert.match(layout,/grid-template-columns:repeat\(2,minmax\(0,1fr\)\)/);assert.match(page,/va-ext-actions[\s\S]*va-ext-profile/);
});
test('AI capacity is raised while retaining atomic daily and session limits',()=>{
 const api=read('ai_chat_api.php'), helper=read('includes/nvidia_advisor.php'), js=read('frontend/js/ai-chat.js');
 assert.match(api,/count\(\$_SESSION\['ai_requests'\]\) >= 1000/);assert.match(helper,/request_count<10000/);assert.match(api,/mb_strlen\(\$question\) > 8000/);assert.match(js,/maxlength="8000"/);assert.match(helper,/'max_tokens'=>2048/);
 // Conversation (welcome chips render inside the stream) sits above the composer; no legacy vai- markup remains.
 assert.ok(js.indexOf('id="vy-chat-stream"')>-1&&js.indexOf('id="vy-chat-stream"')<js.indexOf('class="vy-composer-pill"'));assert.doesNotMatch(js,/class="vai-/);
});
