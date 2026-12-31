import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const projectRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..')

export default async function globalSetup() {
    const database = process.env.DB_DATABASE || ''
    if (process.env.APP_ENV !== 'testing' || !/(^|_)(test|testing)(_|$)/i.test(database)) {
        throw new Error('Browser tests require APP_ENV=testing and an isolated DB_DATABASE ending in test/testing.')
    }

    execFileSync(process.env.PHP_BINARY || 'php', ['tests/browser/prepare.php'], {
        cwd: projectRoot,
        env: process.env,
        stdio: 'inherit',
    })
}
