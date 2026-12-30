// Rich text editor (Jodit, MIT) for .wysiwyg-editor textareas on admin pages.
// Only fetched on pages that have an editor. Jodit keeps the textarea in step,
// so forms post the HTML exactly as they did with Summernote.

const currentTheme = () => (document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'default');

export async function initAdminEditors() {
    const textareas = document.querySelectorAll('.wysiwyg-editor');
    if (!textareas.length) {
        return;
    }

    const { Jodit } = await import('./jodit-setup');

    const editors = [...textareas].map((textarea) => Jodit.make(textarea, {
        theme: currentTheme(),
        height: 300,
        minHeight: 200,
        // Same toolbar as Summernote had: text style, lists, table, link, image, video, source
        buttons: [
            'paragraph', '|',
            'bold', 'italic', 'underline', 'strikethrough', 'eraser', '|',
            'font', 'fontsize', 'brush', '|',
            'ul', 'ol', 'align', '|',
            'table', 'link', 'image', 'video', 'hr', '|',
            'undo', 'redo', '|',
            'source', 'fullsize',
        ],
        // HTML view is a plain textarea: Jodit would otherwise fetch the Ace editor and
        // js-beautify from cdnjs (third-party scripts on admin pages)
        sourceEditor: 'area',
        beautifyHTML: false,
        // Pasted or dropped images go into the HTML as data: URLs, as Summernote did
        uploader: { insertImageAsBase64URI: true },
        // Plain admin form: no "powered by", word/char counter or paste-format prompt
        showCharsCounter: false,
        showWordsCounter: false,
        showXPathInStatusbar: false,
        hidePoweredByJodit: true,
        askBeforePasteHTML: false,
        askBeforePasteFromWord: false,
        defaultActionOnPaste: 'insert_clear_html',
    }));

    // Follow the light/dark toggle while the page is open
    new MutationObserver(() => {
        const theme = currentTheme();
        editors.forEach((editor) => {
            editor.container.classList.toggle('jodit_theme_dark', theme === 'dark');
            editor.container.classList.toggle('jodit_theme_default', theme !== 'dark');
            editor.options.theme = theme;
        });
    }).observe(document.documentElement, { attributes: true, attributeFilter: ['data-bs-theme'] });
}
