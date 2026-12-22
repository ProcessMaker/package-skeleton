/* eslint-disable import/no-extraneous-dependencies */
import { expect, within } from '@storybook/test';
import Vue from 'vue';
import registerGlobalComponents from '../resources/js/componentsDesigner/globalComponents';

registerGlobalComponents(Vue, {
  SampleCatalogForm: { template: '<p>Sample catalog form</p>' },
});
registerGlobalComponents(Vue, {
  SampleCatalogForm: { template: '<p>Replacement</p>' },
});

export default {
  title: 'Components/ScreenBuilder/GlobalComponents',
};

/**
 * Screen Builder's Vue component Editor compiles `templateVue` with no local components,
 * so the tag resolves only by its global name. The first registration of a name wins.
 */
export const ResolvesByGlobalName = {
  render: () => ({ template: '<SampleCatalogForm />' }),
  play: async ({ canvasElement }) => {
    const canvas = within(canvasElement);
    await expect(canvas.getByText('Sample catalog form')).toBeTruthy();
  },
};
