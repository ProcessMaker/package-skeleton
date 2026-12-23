/**
 * Screen Builder's Vue component Editor resolves the tags of `templateVue` by global name.
 * The name is shared by every plugin and by Screen Builder, so a taken one is never replaced.
 */
const OWNER = 'package-skeleton';

export default function registerGlobalComponents(vue, components) {
  // The form and display bundles can load on the same page; both register the same names.
  const owners = window.ProcessMakerGlobalComponentOwners || new Map();
  window.ProcessMakerGlobalComponentOwners = owners;

  Object.entries(components).forEach(([name, component]) => {
    if (vue.options.components[name]) {
      if (owners.get(name) !== OWNER) {
        // eslint-disable-next-line no-console
        console.warn(`[${OWNER}] Component "${name}" is already registered. Rename it in public-screen-components.json.`);
      }
      return;
    }
    vue.component(name, component);
    owners.set(name, OWNER);
  });
}
