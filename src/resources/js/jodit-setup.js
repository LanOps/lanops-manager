// Jodit with the plugins our admin toolbar and pasting need. The 'jodit' entry only
// registers the core plugins; plugins/all would also bring AI and speech features we don't use.
// Loaded lazily by admin-editor.js, so all of this is one chunk on editor pages only.
import { Jodit } from 'jodit';
import 'jodit/es2021/jodit.min.css';
import 'jodit/esm/plugins/add-new-line/add-new-line.js';
import 'jodit/esm/plugins/clean-html/clean-html.js';
import 'jodit/esm/plugins/clipboard/clipboard.js';
import 'jodit/esm/plugins/paste/paste.js';
import 'jodit/esm/plugins/paste-from-word/paste-from-word.js';
import 'jodit/esm/plugins/drag-and-drop/drag-and-drop.js';
import 'jodit/esm/plugins/drag-and-drop-element/drag-and-drop-element.js';
import 'jodit/esm/plugins/focus/focus.js';
import 'jodit/esm/plugins/fullsize/fullsize.js';
import 'jodit/esm/plugins/hr/hr.js';
import 'jodit/esm/plugins/indent/indent.js';
import 'jodit/esm/plugins/justify/justify.js';
import 'jodit/esm/plugins/media/media.js';
import 'jodit/esm/plugins/video/video.js';
import 'jodit/esm/plugins/source/source.js';
import 'jodit/esm/plugins/resizer/resizer.js';
import 'jodit/esm/plugins/resize-handler/resize-handler.js';
import 'jodit/esm/plugins/image-properties/image-properties.js';
import 'jodit/esm/plugins/image-processor/image-processor.js';
import 'jodit/esm/plugins/select/select.js';
import 'jodit/esm/plugins/select-cells/select-cells.js';
import 'jodit/esm/plugins/resize-cells/resize-cells.js';
import 'jodit/esm/plugins/table-keyboard-navigation/table-keyboard-navigation.js';
import 'jodit/esm/plugins/sticky/sticky.js';
import 'jodit/esm/plugins/mobile/mobile.js';
import 'jodit/esm/plugins/tab/tab.js';
import 'jodit/esm/plugins/key-arrow-outside/key-arrow-outside.js';

export { Jodit };
