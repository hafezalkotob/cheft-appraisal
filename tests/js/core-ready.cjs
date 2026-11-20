const assert = require('node:assert/strict');
const test = require('node:test');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const assetPath = path.resolve(__dirname, '../../resources/assets/appraisal.js');
if (!fs.existsSync(assetPath)) {
    test('optional appraisal integration', { skip: 'The appraisal module is not installed.' }, () => {});
} else {
    const source = fs.readFileSync(assetPath, 'utf8');
    for (const early of [true, false]) {
        test('module initializes ' + (early ? 'after the core-ready event' : 'when core is already available'), () => {
            const events = new Map();
            const document = {
                readyState: 'complete', documentElement: { dataset: {} }, querySelector: () => null,
                querySelectorAll: () => [], getElementById: () => null,
                addEventListener: (name, fn) => events.set(name, fn),
            };
            const window = early ? {} : { CheftUploader: {} };
            vm.runInNewContext(source, { window, document, console });
            if (early) {
                assert.equal(document.documentElement.dataset.appraisalInitialized, undefined);
                window.CheftUploader = {};
                assert.ok(events.has('cheft:uploader-ready'));
                events.get('cheft:uploader-ready')();
            }
            assert.equal(document.documentElement.dataset.appraisalInitialized, 'true');
        });
    }
}
