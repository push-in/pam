/**
 * Stand-in for `@ant-design/icons-vue`, which `@fast-crud/ui-naive` imports for its button
 * icons. The admin uses a handful of them; each one is a small inline SVG (24x24, stroke),
 * the rest render nothing. This keeps the icon package and its color helpers out of dist.
 */
import { defineComponent, h, type Component } from 'vue';

const PATHS: Record<string, string> = {
    plus: 'M12 5v14M5 12h14',
    edit: 'M4 20h4L19 9l-4-4L4 16v4zM13.5 6.5l4 4',
    trash: 'M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3',
    sync: 'M20 12a8 8 0 0 1-14.3 4.9M4 12A8 8 0 0 1 18.3 7.1M18 3v4h-4M6 21v-4h4',
    search: 'M11 4a7 7 0 1 0 0 14a7 7 0 0 0 0-14zM20 20l-4-4',
    check: 'M5 12l5 5L20 7',
    close: 'M6 6l12 12M18 6L6 18',
    left: 'M15 6l-6 6l6 6',
    right: 'M9 6l6 6l-6 6',
    up: 'M6 15l6-6l6 6',
    down: 'M6 9l6 6l6-6',
    more: 'M5 12h.01M12 12h.01M19 12h.01',
    eye: 'M2 12s4-7 10-7s10 7 10 7s-4 7-10 7S2 12 2 12zM12 9a3 3 0 1 0 0 6a3 3 0 0 0 0-6z',
    info: 'M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18zM12 11v5M12 8h.01',
};

export function svgIcon(name: string, path: string | undefined): Component {
    return defineComponent({
        name,
        setup() {
            return () =>
                h('span', { class: 'na-icon', role: 'img', 'aria-hidden': 'true' }, path === undefined ? [] : [
                    h('svg', { viewBox: '0 0 24 24', width: '1em', height: '1em', fill: 'none', stroke: 'currentColor', 'stroke-width': 2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }, [h('path', { d: path })]),
                ]);
        },
    });
}

const icon = (name: string, key?: string) => svgIcon(name, key === undefined ? undefined : PATHS[key]);

export const PlusOutlined = icon('PlusOutlined', 'plus');
export const PlusCircleOutlined = icon('PlusCircleOutlined', 'plus');
export const EditOutlined = icon('EditOutlined', 'edit');
export const DeleteOutlined = icon('DeleteOutlined', 'trash');
export const SyncOutlined = icon('SyncOutlined', 'sync');
export const SearchOutlined = icon('SearchOutlined', 'search');
export const CheckOutlined = icon('CheckOutlined', 'check');
export const CloseOutlined = icon('CloseOutlined', 'close');
export const LeftOutlined = icon('LeftOutlined', 'left');
export const RightOutlined = icon('RightOutlined', 'right');
export const ArrowLeftOutlined = icon('ArrowLeftOutlined', 'left');
export const ArrowRightOutlined = icon('ArrowRightOutlined', 'right');
export const CaretUpOutlined = icon('CaretUpOutlined', 'up');
export const CaretDownOutlined = icon('CaretDownOutlined', 'down');
export const DownOutlined = icon('DownOutlined', 'down');
export const EllipsisOutlined = icon('EllipsisOutlined', 'more');
export const EyeOutlined = icon('EyeOutlined', 'eye');
export const InfoCircleOutlined = icon('InfoCircleOutlined', 'info');
export const QuestionCircleOutlined = icon('QuestionCircleOutlined', 'info');
export const NodeIndexOutlined = icon('NodeIndexOutlined');
export const ThunderboltOutlined = icon('ThunderboltOutlined');
export const DragOutlined = icon('DragOutlined');
export const AppstoreOutlined = icon('AppstoreOutlined');
export const ControlOutlined = icon('ControlOutlined');
export const UploadOutlined = icon('UploadOutlined');
export const SwapOutlined = icon('SwapOutlined');
export const CompressOutlined = icon('CompressOutlined');
export const ExpandOutlined = icon('ExpandOutlined');
export const ZoomInOutlined = icon('ZoomInOutlined');
export const ZoomOutOutlined = icon('ZoomOutOutlined');
export const UndoOutlined = icon('UndoOutlined');
export const RedoOutlined = icon('RedoOutlined');
export const LikeOutlined = icon('LikeOutlined');
export const CopyOutlined = icon('CopyOutlined');
