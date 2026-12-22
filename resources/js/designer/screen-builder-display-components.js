/* global Vue */
import VueComponentRenderTemplate from '../components/screen-builder/freeEditor/RenderTemplate';
import VueComponentEditor from '../components/screen-builder/freeEditor/VueComponentEditor.vue';
import { registerCatalogGlobally } from '../componentsDesigner/customComponents';

// Only for screens saved with this control. New screens use Screen Builder's Vue component Editor.
Vue.component('VueComponentRenderTemplate', VueComponentRenderTemplate);
Vue.component('VueComponentEditor', VueComponentEditor);

registerCatalogGlobally(Vue);
