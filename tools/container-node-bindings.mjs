#!/usr/bin/env node
/**
 * Adds the native bindings a container needs to run the front-end tools from this checkout's node_modules.
 *
 * node_modules is installed on the host and mounted into the PHP container, where `jig verify` runs every check —
 * vitest included. npm installs only the host's optional native packages (`@rolldown/binding-darwin-arm64`, …), so
 * rolldown, lightningcss and the Tailwind oxide fail in the container with "Cannot find native binding".
 *
 * The lock file already names every platform's binding with its exact version, tarball and integrity. This script
 * takes the entries whose `os`, `cpu` and `libc` match the container and unpacks each tarball at the entry's own path
 * under node_modules, after checking its integrity. It never runs `npm install`: an install with `--no-save` prunes
 * what an earlier one added, and an install in Core replaces the `@fapost/ui` link made by `npm run dev:link` and
 * prunes the linked checkout's own node_modules.
 *
 * Usage: node tools/container-node-bindings.mjs <platform>-<arch>-<libc>
 *   e.g. linux-arm64-glibc — what `node -p` prints inside the container through the Makefile's EXEC
 *   (see `make node-container-bindings` and tools/worktree-setup).
 *
 * Safe to run again: a binding already present at the lock's version is left alone. A `npm ci` removes the bindings;
 * run it again after one.
 */
import {execFileSync} from 'node:child_process'
import {createHash} from 'node:crypto'
import {existsSync, mkdirSync, readFileSync, rmSync} from 'node:fs'
import {dirname, join, resolve} from 'node:path'
import {fileURLToPath} from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const target = process.argv[2] ?? ''
const match = /^([a-z0-9]+)-([a-z0-9]+)-(glibc|musl)$/.exec(target)

if (!match) {
    console.error('[node-bindings] usage: node tools/container-node-bindings.mjs <platform>-<arch>-<glibc|musl>')
    process.exit(2)
}

const [, platform, arch, libc] = match

/**
 * Whether a lock entry's platform field admits a value: absent admits everything, `!x` excludes x.
 *
 * @param {string[]|undefined} field
 * @param {string} value
 */
function admits(field, value) {
    if (!field || field.length === 0) {
        return true
    }

    if (field.includes(`!${value}`)) {
        return false
    }

    return field.some((entry) => !entry.startsWith('!')) ? field.includes(value) : true
}

/** @param {string} path */
function installedVersion(path) {
    try {
        return JSON.parse(readFileSync(join(root, path, 'package.json'), 'utf8')).version ?? null
    } catch {
        return null
    }
}

const lock = JSON.parse(readFileSync(join(root, 'package-lock.json'), 'utf8'))
const wanted = Object.entries(lock.packages ?? {}).filter(([path, entry]) =>
    path.startsWith('node_modules/')
    && entry.optional === true
    && (entry.os || entry.cpu)
    && admits(entry.os, platform)
    && admits(entry.cpu, arch)
    && admits(entry.libc, libc)
    && typeof entry.resolved === 'string'
    && typeof entry.integrity === 'string'
    // Only into a node_modules that exists: a nested one belongs to a package this host may not have installed.
    && existsSync(join(root, path.slice(0, path.lastIndexOf('node_modules/') + 'node_modules'.length))),
)

let added = 0

for (const [path, entry] of wanted) {
    if (installedVersion(path) === entry.version) {
        continue
    }

    const response = await fetch(entry.resolved)

    if (!response.ok) {
        console.error(`[node-bindings] ${entry.resolved}: HTTP ${response.status}`)
        process.exit(1)
    }

    const tarball = Buffer.from(await response.arrayBuffer())
    const [algorithm, expected] = entry.integrity.split(' ')[0].split(/-(.*)/s)
    const actual = createHash(algorithm).update(tarball).digest('base64')

    if (actual !== expected) {
        console.error(`[node-bindings] ${path}: integrity mismatch, nothing unpacked`)
        process.exit(1)
    }

    const dir = join(root, path)
    rmSync(dir, {recursive: true, force: true})
    mkdirSync(dir, {recursive: true})
    execFileSync('tar', ['-xzf', '-', '--strip-components=1', '-C', dir], {input: tarball})

    console.log(`[node-bindings] ${path}@${entry.version}`)
    added++
}

console.log(`[node-bindings] ${target}: ${added} added, ${wanted.length - added} already present`)
