import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { generateHTML, type JSONContent } from '@tiptap/core';
import { EditorContent, useEditor, useEditorState, type Editor } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import Highlight from '@tiptap/extension-highlight';
import Image from '@tiptap/extension-image';
import Mention from '@tiptap/extension-mention';
import { TableKit } from '@tiptap/extension-table';
import { Placeholder } from '@tiptap/extensions';
import type { SuggestionKeyDownProps, SuggestionProps } from '@tiptap/suggestion';
import {
    ArrowUp, AtSign, Bold, ChevronRight, Code, Code2, Heading1, Heading2, Heading3, Highlighter, ImageIcon, Italic, Link2, List, ListOrdered,
    LoaderCircle, Minus, Paperclip, Plus, Quote, Smile, Star, Strikethrough, Table, Underline,
} from 'lucide-react';

export type MentionMember = { id: number; name: string; email: string };
export type UploadedFile = { url: string; name: string };
export type RichComment = { body: string; content: JSONContent };

const EMOJIS = ['😀', '😂', '😊', '😍', '🤔', '😅', '😢', '😮', '😎', '🙏', '👍', '👎', '👏', '🙌', '💪', '🤝', '👀', '✅', '❌', '⚠️', '🔥', '🎉', '🚀', '⭐', '💡', '📌', '📎', '📅', '⏰', '🐛', '🛠️', '📈', '❤️', '💯', '✨', '🏆'];
const APPRECIATIONS = ['🎉 Great work!', '🙌 Thank you!', '⭐ Nice job!', '💪 Way to go!', '🚀 Shipped it!', '🏆 Outstanding!'];

/**
 * The formatting a comment may use. Shared by the editor and by the read-only view, so both agree on what a comment can contain.
 */
function baseExtensions() {
    return [
        StarterKit.configure({ link: { openOnClick: false, autolink: true, defaultProtocol: 'https', HTMLAttributes: { rel: 'noopener noreferrer nofollow', target: '_blank' } } }),
        Highlight,
        Image.configure({ HTMLAttributes: { class: 'rich-text-image' } }),
        TableKit.configure({ table: { resizable: false } }),
    ];
}

const mentionView = Mention.configure({ HTMLAttributes: { class: 'rich-text-mention' }, renderText: ({ node }) => `@${node.attrs.label ?? node.attrs.id}` });

/**
 * Shows a saved comment with its formatting.
 */
export function RichTextView({ content }: { content: JSONContent }) {
    const html = useMemo(() => {
        try {
            return generateHTML(content, [...baseExtensions(), mentionView]);
        } catch {
            return '';
        }
    }, [content]);

    return <div className="rich-text text-sm" dangerouslySetInnerHTML={{ __html: html }} />;
}

type MentionMenu = { items: MentionMember[]; index: number; rect: DOMRect | null; select: (member: MentionMember) => void };
type Panel = 'insert' | 'emoji' | 'praise' | 'files' | null;

/**
 * A comment box with headings, lists, tables, code, quotes, links, images, files, emoji, mentions and appreciations.
 * Ctrl/Cmd + Enter posts.
 */
export function RichCommentEditor({ members, placeholder, onSubmit, onUpload }: {
    members: MentionMember[];
    placeholder: string;
    onSubmit: (comment: RichComment) => Promise<void>;
    onUpload: (file: File) => Promise<UploadedFile>;
}) {
    const membersRef = useRef(members);
    membersRef.current = members;
    const [mentionMenu, setMentionMenu] = useState<MentionMenu | null>(null);
    const mentionRef = useRef<MentionMenu | null>(null);
    mentionRef.current = mentionMenu;
    const [panel, setPanel] = useState<Panel>(null);
    const [busy, setBusy] = useState<'posting' | 'uploading' | null>(null);
    const [error, setError] = useState('');
    const submitRef = useRef<() => void>(() => {});
    const imageInput = useRef<HTMLInputElement>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const wrapper = useRef<HTMLDivElement>(null);

    const extensions = useMemo(() => [
        ...baseExtensions(),
        Placeholder.configure({ placeholder }),
        Mention.configure({
            HTMLAttributes: { class: 'rich-text-mention' },
            renderText: ({ node }) => `@${node.attrs.label ?? node.attrs.id}`,
            suggestion: {
                char: '@',
                items: ({ query }) => membersRef.current
                    .filter((member) => `${member.name} ${member.email}`.toLowerCase().includes(query.toLowerCase()))
                    .slice(0, 6),
                render: () => {
                    const open = (props: SuggestionProps<MentionMember>) => setMentionMenu((current) => ({
                        items: props.items,
                        index: Math.min(current?.index ?? 0, Math.max(props.items.length - 1, 0)),
                        rect: props.clientRect?.() ?? null,
                        select: (member) => props.command({ id: String(member.id), label: member.name }),
                    }));

                    return {
                        onStart: open,
                        onUpdate: open,
                        onExit: () => setMentionMenu(null),
                        onKeyDown: ({ event }: SuggestionKeyDownProps) => {
                            const menu = mentionRef.current;
                            if (!menu || menu.items.length === 0) {
                                return false;
                            }
                            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                                const step = event.key === 'ArrowDown' ? 1 : -1;
                                setMentionMenu({ ...menu, index: (menu.index + step + menu.items.length) % menu.items.length });
                                return true;
                            }
                            if (event.key === 'Enter' || event.key === 'Tab') {
                                menu.select(menu.items[menu.index]);
                                return true;
                            }
                            if (event.key === 'Escape') {
                                setMentionMenu(null);
                                return true;
                            }
                            return false;
                        },
                    };
                },
            },
        }),
    ], [placeholder]);

    const editor = useEditor({
        extensions,
        editorProps: {
            attributes: { class: 'rich-text min-h-[52px] max-h-72 overflow-y-auto text-sm outline-none', 'aria-label': 'Comment' },
            handleKeyDown: (_view, event) => {
                if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                    submitRef.current();
                    return true;
                }
                return false;
            },
        },
    });

    const active = useEditorState({
        editor,
        selector: ({ editor: current }) => ({
            bold: current?.isActive('bold') ?? false,
            italic: current?.isActive('italic') ?? false,
            underline: current?.isActive('underline') ?? false,
            strike: current?.isActive('strike') ?? false,
            link: current?.isActive('link') ?? false,
            highlight: current?.isActive('highlight') ?? false,
            code: current?.isActive('code') ?? false,
            bulletList: current?.isActive('bulletList') ?? false,
            orderedList: current?.isActive('orderedList') ?? false,
            empty: current?.isEmpty ?? true,
        }),
    });

    useEffect(() => {
        if (!panel) {
            return;
        }
        const close = (event: MouseEvent) => {
            if (!wrapper.current?.contains(event.target as Node)) {
                setPanel(null);
            }
        };
        document.addEventListener('mousedown', close);
        return () => document.removeEventListener('mousedown', close);
    }, [panel]);

    async function submit(): Promise<void> {
        if (!editor || editor.isEmpty || busy) {
            return;
        }
        setBusy('posting');
        setError('');
        try {
            await onSubmit({ body: editor.getText({ blockSeparator: '\n' }).trim().slice(0, 10000), content: editor.getJSON() });
            editor.commands.clearContent(true);
        } catch (caught) {
            const apiError = caught as { message?: string };
            setError(apiError.message ?? 'Your comment could not be posted.');
        } finally {
            setBusy(null);
        }
    }
    submitRef.current = () => void submit();

    async function upload(file: File | undefined, asImage: boolean): Promise<void> {
        if (!file || !editor) {
            return;
        }
        setBusy('uploading');
        setError('');
        try {
            const uploaded = await onUpload(file);
            const chain = editor.chain().focus();
            if (asImage) {
                chain.setImage({ src: uploaded.url, alt: uploaded.name, title: uploaded.name }).run();
            } else {
                chain.insertContent([{ type: 'text', text: `📎 ${uploaded.name}`, marks: [{ type: 'link', attrs: { href: uploaded.url } }] }, { type: 'text', text: ' ' }]).run();
            }
        } catch (caught) {
            const apiError = caught as { message?: string; errors?: Record<string, string[]> };
            setError(apiError.errors?.file?.[0] ?? apiError.message ?? 'The file could not be uploaded.');
        } finally {
            setBusy(null);
        }
    }

    function editLink(target: Editor): void {
        const previous = target.getAttributes('link').href as string | undefined;
        const url = window.prompt('Link address', previous ?? 'https://');
        if (url === null) {
            return;
        }
        if (url.trim() === '') {
            target.chain().focus().extendMarkRange('link').unsetLink().run();
            return;
        }
        if (target.state.selection.empty && !target.isActive('link')) {
            target.chain().focus().insertContent([{ type: 'text', text: url.trim(), marks: [{ type: 'link', attrs: { href: url.trim() } }] }, { type: 'text', text: ' ' }]).run();
            return;
        }
        target.chain().focus().extendMarkRange('link').setLink({ href: url.trim() }).run();
    }

    function insertText(text: string): void {
        editor?.chain().focus().insertContent(text).run();
        setPanel(null);
    }

    if (!editor) {
        return null;
    }

    const run = (action: (chain: ReturnType<Editor['chain']>) => ReturnType<Editor['chain']>) => () => {
        action(editor.chain().focus()).run();
        setPanel(null);
    };

    return <div ref={wrapper} className="relative rounded-xl border border-[#cfcbca] focus-within:border-[#4573d2] dark:border-[#565557]">
        <div className="flex flex-wrap items-center gap-0.5 border-b border-[#edeae9] px-2 py-1 text-[#6d6e6f] dark:border-[#3d3e40] dark:text-[#a2a0a2]">
            <ToolButton label="Bold" active={active?.bold} onClick={run((chain) => chain.toggleBold())}><Bold size={15} /></ToolButton>
            <ToolButton label="Italic" active={active?.italic} onClick={run((chain) => chain.toggleItalic())}><Italic size={15} /></ToolButton>
            <ToolButton label="Underline" active={active?.underline} onClick={run((chain) => chain.toggleUnderline())}><Underline size={15} /></ToolButton>
            <ToolButton label="Strikethrough" active={active?.strike} onClick={run((chain) => chain.toggleStrike())}><Strikethrough size={15} /></ToolButton>
            <ToolButton label="Link" active={active?.link} onClick={() => editLink(editor)}><Link2 size={15} /></ToolButton>
            <ToolButton label="Highlight" active={active?.highlight} onClick={run((chain) => chain.toggleHighlight())}><Highlighter size={15} /></ToolButton>
            <ToolButton label="Inline code" active={active?.code} onClick={run((chain) => chain.toggleCode())}><Code size={15} /></ToolButton>
            <ToolButton label="Bulleted list" active={active?.bulletList} onClick={run((chain) => chain.toggleBulletList())}><List size={15} /></ToolButton>
            <ToolButton label="Numbered list" active={active?.orderedList} onClick={run((chain) => chain.toggleOrderedList())}><ListOrdered size={15} /></ToolButton>
        </div>

        <div className="px-3 pt-2"><EditorContent editor={editor} /></div>

        <div className="flex items-center justify-between px-2 pb-2 pt-1 text-[#6d6e6f] dark:text-[#a2a0a2]">
            <div className="flex items-center gap-0.5">
                <ToolButton label="Insert" active={panel === 'insert' || panel === 'files'} onClick={() => setPanel(panel === 'insert' ? null : 'insert')}><Plus size={17} /></ToolButton>
                <ToolButton label="Emoji" active={panel === 'emoji'} onClick={() => setPanel(panel === 'emoji' ? null : 'emoji')}><Smile size={17} /></ToolButton>
                <ToolButton label="Mention someone" onClick={() => { editor.chain().focus().insertContent('@').run(); setPanel(null); }}><AtSign size={16} /></ToolButton>
                <ToolButton label="Appreciation" active={panel === 'praise'} onClick={() => setPanel(panel === 'praise' ? null : 'praise')}><Star size={17} /></ToolButton>
                {busy === 'uploading' && <span className="ml-1 flex items-center gap-1 text-xs"><LoaderCircle size={13} className="animate-spin" />Uploading…</span>}
            </div>
            <button type="button" aria-label="Post comment" disabled={busy !== null || (active?.empty ?? true)} onClick={() => void submit()} className="grid size-8 place-items-center rounded-lg bg-[#4573d2] text-white disabled:opacity-40">
                {busy === 'posting' ? <LoaderCircle size={16} className="animate-spin" /> : <ArrowUp size={17} />}
            </button>
        </div>
        {error && <p className="px-3 pb-2 text-xs font-semibold text-[#b64545]">{error}</p>}

        {(panel === 'insert' || panel === 'files') && <Menu>
            <MenuItem icon={<Heading1 size={16} />} label="Large heading" onClick={run((chain) => chain.toggleHeading({ level: 1 }))} />
            <MenuItem icon={<Heading2 size={16} />} label="Medium heading" onClick={run((chain) => chain.toggleHeading({ level: 2 }))} />
            <MenuItem icon={<Heading3 size={16} />} label="Small heading" onClick={run((chain) => chain.toggleHeading({ level: 3 }))} />
            <MenuDivider />
            <MenuItem icon={<List size={16} />} label="Bulleted list" onClick={run((chain) => chain.toggleBulletList())} />
            <MenuItem icon={<ListOrdered size={16} />} label="Numbered list" onClick={run((chain) => chain.toggleOrderedList())} />
            <MenuDivider />
            <MenuItem icon={<AtSign size={16} />} label="Mention" onClick={run((chain) => chain.insertContent('@'))} />
            <MenuItem icon={<Smile size={16} />} label="Emoji" onClick={() => setPanel('emoji')} />
            <MenuItem icon={<Link2 size={16} />} label="Embed link" onClick={() => { setPanel(null); editLink(editor); }} />
            <MenuDivider />
            <MenuItem icon={<Table size={16} />} label="Table" onClick={run((chain) => chain.insertTable({ rows: 3, cols: 3, withHeaderRow: true }))} />
            <MenuItem icon={<Minus size={16} />} label="Divider" onClick={run((chain) => chain.setHorizontalRule())} />
            <MenuItem icon={<Quote size={16} />} label="Quote" onClick={run((chain) => chain.toggleBlockquote())} />
            <MenuItem icon={<Code2 size={16} />} label="Code block" onClick={run((chain) => chain.toggleCodeBlock())} />
            <MenuDivider />
            <MenuItem icon={<ImageIcon size={16} />} label="Image" onClick={() => { setPanel(null); imageInput.current?.click(); }} />
            <div className="relative" onMouseEnter={() => setPanel('files')}>
                <MenuItem icon={<Paperclip size={16} />} label="Attach files" trailing={<ChevronRight size={15} />} onClick={() => setPanel(panel === 'files' ? 'insert' : 'files')} />
                {panel === 'files' && <div className="absolute bottom-0 left-full ml-1 w-48 rounded-lg border border-[#e0dedd] bg-white p-1 shadow-xl dark:border-[#3d3e40] dark:bg-[#252628]">
                    <MenuItem icon={<Paperclip size={16} />} label="From your computer" onClick={() => { setPanel(null); fileInput.current?.click(); }} />
                </div>}
            </div>
        </Menu>}

        {panel === 'emoji' && <div className="absolute bottom-12 left-2 z-30 grid w-72 grid-cols-9 gap-0.5 rounded-xl border border-[#e0dedd] bg-white p-2 shadow-xl dark:border-[#3d3e40] dark:bg-[#252628]">
            {EMOJIS.map((emoji) => <button key={emoji} type="button" aria-label={`Insert ${emoji}`} onMouseDown={(event) => event.preventDefault()} onClick={() => insertText(emoji)} className="grid size-7 place-items-center rounded text-lg hover:bg-[#f1f0ef] dark:hover:bg-[#2f3032]">{emoji}</button>)}
        </div>}

        {panel === 'praise' && <div className="absolute bottom-12 left-24 z-30 grid w-56 gap-0.5 rounded-xl border border-[#e0dedd] bg-white p-1 shadow-xl dark:border-[#3d3e40] dark:bg-[#252628]">
            <p className="px-2 pb-1 pt-1.5 text-[11px] font-semibold uppercase tracking-wide text-[#6d6e6f]">Send an appreciation</p>
            {APPRECIATIONS.map((text) => <button key={text} type="button" onMouseDown={(event) => event.preventDefault()} onClick={() => insertText(`${text} `)} className="rounded-md px-2 py-1.5 text-left text-sm hover:bg-[#f1f0ef] dark:hover:bg-[#2f3032]">{text}</button>)}
        </div>}

        {mentionMenu && mentionMenu.items.length > 0 && <MentionList menu={mentionMenu} anchor={wrapper.current} />}

        <input ref={imageInput} type="file" accept="image/png,image/jpeg,image/webp" className="hidden" onChange={(event) => { void upload(event.target.files?.[0], true); event.target.value = ''; }} />
        <input ref={fileInput} type="file" className="hidden" onChange={(event) => { void upload(event.target.files?.[0], false); event.target.value = ''; }} />
    </div>;
}

function MentionList({ menu, anchor }: { menu: MentionMenu; anchor: HTMLElement | null }) {
    const box = anchor?.getBoundingClientRect();
    const left = menu.rect && box ? Math.max(0, menu.rect.left - box.left) : 8;

    return <div style={{ left }} className="absolute bottom-full z-40 mb-1 w-64 rounded-xl border border-[#e0dedd] bg-white p-1 shadow-xl dark:border-[#3d3e40] dark:bg-[#252628]" role="listbox" aria-label="Mention a teammate">
        {menu.items.map((member, index) => <button key={member.id} type="button" role="option" aria-selected={index === menu.index} onMouseDown={(event) => { event.preventDefault(); menu.select(member); }} className={`flex w-full items-center gap-2 rounded-md px-2 py-1.5 text-left text-sm ${index === menu.index ? 'bg-[#f1f0ef] dark:bg-[#2f3032]' : ''}`}>
            <span className="grid size-6 shrink-0 place-items-center rounded-full bg-brand-100 text-[9px] font-bold text-brand-700 dark:bg-brand-900 dark:text-brand-300">{member.name.split(' ').map((part) => part[0]).join('').slice(0, 2).toUpperCase()}</span>
            <span className="min-w-0"><span className="block truncate font-semibold">{member.name}</span><span className="block truncate text-xs text-[#6d6e6f]">{member.email}</span></span>
        </button>)}
    </div>;
}

function ToolButton({ label, active = false, onClick, children }: { label: string; active?: boolean; onClick: () => void; children: ReactNode }) {
    return <button type="button" title={label} aria-label={label} aria-pressed={active} onMouseDown={(event) => event.preventDefault()} onClick={onClick} className={`grid size-7 place-items-center rounded-md hover:bg-[#f1f0ef] dark:hover:bg-[#2f3032] ${active ? 'bg-[#e8eefa] text-[#4573d2] dark:bg-[#26324a] dark:text-[#8eaaf0]' : ''}`}>{children}</button>;
}

function Menu({ children }: { children: ReactNode }) {
    return <div className="absolute bottom-12 left-2 z-30 w-60 rounded-xl border border-[#e0dedd] bg-white p-1 shadow-xl dark:border-[#3d3e40] dark:bg-[#252628]" role="menu">{children}</div>;
}

function MenuItem({ icon, label, trailing, onClick }: { icon: ReactNode; label: string; trailing?: ReactNode; onClick: () => void }) {
    return <button type="button" role="menuitem" onMouseDown={(event) => event.preventDefault()} onClick={onClick} className="flex w-full items-center gap-3 rounded-md px-2 py-1.5 text-left text-sm hover:bg-[#f1f0ef] dark:hover:bg-[#2f3032]"><span className="text-[#6d6e6f] dark:text-[#a2a0a2]">{icon}</span><span className="flex-1">{label}</span>{trailing}</button>;
}

function MenuDivider() {
    return <hr className="my-1 border-[#edeae9] dark:border-[#3d3e40]" />;
}
