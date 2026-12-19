// Browser regression for the unsaved upload preview; all requests are intercepted.
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright-core');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');

const root = path.resolve(__dirname, '../..');
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'public/build/manifest.json')));
const entry = manifest['resources/js/app.js'].file;
const styles = [manifest['resources/css/app.css'].file, ...(manifest['resources/js/app.js'].css || [])]
    .map(file => `<link rel="stylesheet" href="/build/${file}">`).join('');
const template = fs.readFileSync(path.join(root, 'resources/views/dokumen/create.blade.php'), 'utf8');
const panel = template.match(/<aside class="preview-panel create-preview-panel[\s\S]*?<\/aside>/)[0]
    .replace("{{ route('dokumen.preview-upload') }}", '/preview-upload');
const html = `<!doctype html><html><head><meta name="csrf-token" content="test">${styles}</head><body>
<main class="document-create"><div class="document-create-grid">
<form id="document-create-form">
    <input type="hidden" name="_token" value="test">
    <input name="judul" value="Judul awal"><input name="perihal">
    <input type="file" name="file_dokumen" required>
    <label><input type="radio" name="submit_mode" value="ajukan" checked>Ajukan</label>
    <label><input type="radio" name="submit_mode" value="internal">Arsip</label>
    <button type="submit">Simpan</button>
</form>${panel}</div></main>
<script type="module" src="/build/${entry}"></script></body></html>`;
const fixture = path.join(require('node:os').tmpdir(), `simpel-upload-preview-${process.pid}.pdf`);
execFileSync('php', [path.join(__dirname, 'create-preview-fixture.php'), fixture]);
const pdf = fs.readFileSync(fixture);
fs.unlinkSync(fixture);

(async () => {
    const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH, headless: true });
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    const requests = [];
    let failure = false;
    page.on('pageerror', error => errors.push(error.message));
    await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: html });
        if (url.pathname === '/preview-upload') {
            assert.equal(route.request().method(), 'POST');
            const body = route.request().postData();
            requests.push(body);
            if (body.includes('filename="lambat.docx"')) {
                await new Promise(resolve => setTimeout(resolve, 800));
                return route.fulfill({ status: 422, contentType: 'application/json', body: '{"message":"Respons lama"}' }).catch(() => {});
            }
            if (failure) {
                return route.fulfill({ status: 422, contentType: 'application/json', body: '{"errors":{"file_dokumen":["Berkas tidak dapat dibaca."]}}' });
            }
            return route.fulfill({ contentType: 'application/pdf', body: pdf, headers: { 'X-Preview-Bytes': String(pdf.length) } });
        }
        if (url.hostname === 'localhost' && url.pathname.startsWith('/build/')) {
            const contentType = url.pathname.endsWith('.css') ? 'text/css' : 'text/javascript';
            return route.fulfill({ contentType, body: fs.readFileSync(root + '/public' + url.pathname) });
        }
        return route.abort();
    });
    const input = page.locator('input[type=file]');
    const select = name => input.setInputFiles({ name, mimeType: 'application/octet-stream', buffer: Buffer.from('test') });
    const ready = () => page.waitForFunction(() => document.querySelector('[data-preview-page-count]').textContent === 'Halaman 1 dari 92'
        && !document.querySelector('[data-preview-page-count]').hidden
        && document.querySelector('[data-preview-status]').textContent === '');
    try {
        await page.goto('http://localhost/');
        await page.locator('[data-preview-empty]').waitFor();
        assert.equal(requests.length, 0);

        await select('awal.docx');
        await ready();
        assert.match(requests.at(-1), /filename="awal.docx"/);
        assert.match(requests.at(-1), /Judul awal/);
        assert.equal(await page.locator('[data-preview-open]').isVisible(), true);
        const scroll = page.locator('.document-preview-scroll');
        await scroll.evaluate(element => { element.scrollTop = element.scrollHeight; });
        await page.locator('[data-page-number="92"] canvas').waitFor();
        for (const width of [375, 768, 1280]) {
            await page.setViewportSize({ width, height: 900 });
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true);
        }

        await page.locator('input[value=internal]').check();
        await ready();
        assert.match(requests.at(-1), /name="submit_mode"\s+internal/);

        await page.locator('input[name=judul]').fill('Judul baru');
        await ready();
        assert.match(requests.at(-1), /Judul baru/);

        const delayedRequest = page.waitForRequest(request => request.postData()?.includes('filename="lambat.docx"'));
        await select('lambat.docx');
        await delayedRequest;
        await page.waitForFunction(() => document.querySelector('[data-preview-filename]').textContent === 'lambat.docx');
        await select('baru.docx');
        await ready();
        await page.waitForTimeout(1000);
        assert.equal(await page.locator('[data-preview-status]').textContent(), '');
        assert.equal(await page.locator('[data-preview-filename]').textContent(), 'baru.docx');

        failure = true;
        await select('gagal.docx');
        await page.getByText('Berkas tidak dapat dibaca.').waitFor();
        assert.equal(await page.locator('[data-preview-pages]').isHidden(), true);
        failure = false;
        await page.locator('[data-preview-retry]').click();
        await ready();

        await input.setInputFiles([]);
        await page.locator('[data-preview-empty]').waitFor();
        assert.equal(await page.locator('[data-preview-open]').isHidden(), true);
        assert.deepEqual(errors, []);
        console.log('Upload preview browser: passed');
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
