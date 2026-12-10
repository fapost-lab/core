// @vitest-environment happy-dom
import { describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import FileField from './FileField.vue'
import type { FileUploader, UploadOutcome } from '../upload'

const texts = {
    upload_choose: 'Choose a file',
    upload_remove: 'Remove',
    upload_failed: 'Could not upload.',
    upload_too_large: 'Too large.',
    upload_too_many: 'Too many.',
}

function done(handle: string, name = 'a.pdf'): UploadOutcome {
    return { ok: true, file: { handle, name, size: 10, mime: 'application/pdf' } }
}

function pick(wrapper: ReturnType<typeof mount>, files: File[]) {
    const input = wrapper.find('input[type=file]')

    Object.defineProperty(input.element, 'files', { value: files, configurable: true })

    return input.trigger('change')
}

function file(name: string, bytes = 10): File {
    return new File([new Uint8Array(bytes)], name, { type: 'application/pdf' })
}

function mountField(uploader: FileUploader, props: Record<string, unknown> = {}) {
    return mount(FileField, { props: { id: 'f-cv', fieldId: 'cv', uploader, texts, ...props } })
}

describe('FileField', () => {
    it('uploads a file when it is picked and answers with its handle', async () => {
        const uploader = vi.fn<FileUploader>(async (_field, _file, onProgress) => {
            onProgress(0.5)

            return done('H1')
        })
        const wrapper = mountField(uploader)

        await pick(wrapper, [file('a.pdf')])
        await flushPromises()

        expect(uploader).toHaveBeenCalledWith('cv', expect.any(File), expect.any(Function))
        expect(wrapper.emitted('update:value')?.at(-1)).toEqual([['H1']])
        expect(wrapper.text()).toContain('a.pdf')
    })

    it('takes a file off the list and answers without its handle', async () => {
        let count = 0
        const wrapper = mountField(async () => done(`H${++count}`))

        await pick(wrapper, [file('a.pdf'), file('b.pdf')])
        await flushPromises()

        expect(wrapper.emitted('update:value')?.at(-1)).toEqual([['H1', 'H2']])

        await wrapper.findAll('button').find((button) => button.text() === 'Remove')?.trigger('click')

        expect(wrapper.emitted('update:value')?.at(-1)).toEqual([['H2']])
        expect(wrapper.text()).not.toContain('a.pdf')
    })

    it('shows the server\'s message for a refused file and keeps it out of the answer', async () => {
        const wrapper = mountField(async () => ({ ok: false, message: 'Not an allowed type.' }))

        await pick(wrapper, [file('a.pdf')])
        await flushPromises()

        expect(wrapper.text()).toContain('Not an allowed type.')
        expect(wrapper.emitted('update:value')?.at(-1)).toEqual([[]])
    })

    it('falls back to the failure text when the server gave no message', async () => {
        const wrapper = mountField(async () => ({ ok: false, message: null }))

        await pick(wrapper, [file('a.pdf')])
        await flushPromises()

        expect(wrapper.text()).toContain('Could not upload.')
    })

    it('does not send a file over the size limit or past the count limit', async () => {
        const uploader = vi.fn<FileUploader>(async () => done('H1'))
        const wrapper = mountField(uploader, { maxFiles: 2, maxSizeMb: 1 })

        await pick(wrapper, [file('big.pdf', 2 * 1024 * 1024)])
        await flushPromises()

        expect(uploader).not.toHaveBeenCalled()
        expect(wrapper.text()).toContain('Too large.')

        await pick(wrapper, [file('a.pdf'), file('b.pdf'), file('c.pdf')])
        await flushPromises()

        expect(uploader).toHaveBeenCalledTimes(2)
        expect(wrapper.text()).toContain('Too many.')
    })

    it('replaces the file of a single-file field', async () => {
        let count = 0
        const wrapper = mountField(async () => done(`H${++count}`), { maxFiles: 1 })

        await pick(wrapper, [file('a.pdf')])
        await flushPromises()
        await pick(wrapper, [file('b.pdf')])
        await flushPromises()

        expect(wrapper.emitted('update:value')?.at(-1)).toEqual([['H2']])
        expect(wrapper.find('input[type=file]').attributes('multiple')).toBeUndefined()
    })

    it('ignores the result of a file taken off while it was uploading', async () => {
        let finish: (outcome: UploadOutcome) => void = () => undefined
        const wrapper = mountField(() => new Promise<UploadOutcome>((resolve) => { finish = resolve }))

        await pick(wrapper, [file('a.pdf')])
        await wrapper.findAll('button').find((button) => button.text() === 'Remove')?.trigger('click')
        finish(done('H1'))
        await flushPromises()

        expect(wrapper.emitted('update:value')?.at(-1)).toEqual([[]])
    })

    it('hints the picker with the MIME types the server sent, and many files when no limit is set', () => {
        const wrapper = mountField(async () => done('H1'), { accept: ['image/png', 'application/pdf'] })
        const input = wrapper.find('input[type=file]')

        expect(input.attributes('accept')).toBe('image/png,application/pdf')
        expect(input.attributes('multiple')).toBeDefined()
    })

    it('gives the picker no hint of its own when the server sent no types', () => {
        const wrapper = mountField(async () => done('H1'))

        expect(wrapper.find('input[type=file]').attributes('accept')).toBe('')
    })
})
