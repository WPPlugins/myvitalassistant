/**
 * The "MyVitalAssistant Form" block: pick a form, it appears on the page.
 *
 * No JSX and no build step, on purpose. This plugin is one PHP file plus
 * this, and adding a toolchain to compile a dropdown would cost more to
 * maintain than the dropdown is worth. wp.element.createElement is what JSX
 * compiles to anyway, and wp-blocks, wp-element, wp-block-editor and
 * wp-components are already loaded on every editor screen.
 *
 * The form list arrives from PHP in myvitaForms, never fetched from here:
 * reading it from the collector needs this site's token, and no editor
 * session should ever be carrying that.
 *
 * The block saves nothing to post content but its attribute, and renders
 * server side through the same shortcode a person can type by hand. So a
 * page keeps working if the block is ever removed, and both routes to a
 * form on a page are the same route.
 */
(function (blocks, element, blockEditor, components) {
  var el = element.createElement;
  var data = window.myvitaForms || { forms: [], build: '' };

  blocks.registerBlockType('myvitalassistant/form', {
    title: 'MyVitalAssistant Form',
    // Deliberately the same icon family WordPress uses for its own form
    // block, because this IS a form to whoever is placing it.
    icon: 'feedback',
    category: 'widgets',
    attributes: { code: { type: 'string', default: '' } },

    edit: function (props) {
      var code = props.attributes.code;
      var forms = data.forms || [];

      // NOTHING TO CHOOSE IS ITS OWN STATE, and it is not an error. A brand
      // new account has no forms yet, and a picker with one empty row reads
      // as broken. Say where forms come from instead.
      if (!forms.length) {
        return el(
          components.Placeholder,
          { icon: 'feedback', label: 'MyVitalAssistant Form' },
          el(
            'p',
            null,
            'No forms yet, or this site is not linked to your account. Build a form in MyVitalAssistant and it appears here.'
          ),
          data.build
            ? el(
                components.Button,
                { variant: 'secondary', href: data.build },
                'Open plugin settings'
              )
            : null
        );
      }

      var options = [{ label: 'Choose a form', value: '' }];
      forms.forEach(function (f) {
        options.push({ label: f.name, value: f.code });
      });

      var chosen = null;
      forms.forEach(function (f) {
        if (f.code === code) chosen = f;
      });

      var picker = el(components.SelectControl, {
        label: 'Form',
        value: code,
        options: options,
        onChange: function (v) {
          props.setAttributes({ code: v });
        },
      });

      return el(
        element.Fragment,
        null,
        // The same control in the sidebar as well as in the block, so it can
        // be changed later without hunting: once a form is chosen the block
        // shows its name rather than a dropdown, and a person who wants to
        // swap it should not have to guess where that lives.
        el(
          blockEditor.InspectorControls,
          null,
          el(components.PanelBody, { title: 'MyVitalAssistant Form' }, picker)
        ),
        el(
          components.Placeholder,
          {
            icon: 'feedback',
            label: 'MyVitalAssistant Form',
            instructions: chosen
              ? 'This form is hosted in MyVitalAssistant. Editing it there updates every page it is on.'
              : 'Pick which form to place here.',
          },
          chosen
            ? el('p', { style: { fontWeight: 600, margin: 0 } }, chosen.name)
            : null,
          picker
        )
      );
    },

    // Rendered by PHP through the shortcode, so there is one implementation
    // of "what a placed form is" rather than two that can disagree.
    save: function () {
      return null;
    },
  });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components);
