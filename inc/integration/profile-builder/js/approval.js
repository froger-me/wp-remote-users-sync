jQuery(function ($) {
	function choices(form) {
		var selected = { approved: [], rejected: [] };

		form.find('.wppb-epaa-actions input[type="checkbox"]').each(function () {
			var control = $(this);
			var row = control.closest('li');
			var fieldId = row.find('[data-wppb-epaa-approval-action="true"]').first().attr('data-wppb-epaa-field-id');

			if (fieldId) {
				selected[control.prop('checked') ? 'approved' : 'rejected'].push(fieldId);
			}
		});

		return selected;
	}

	// Read the checked control for each Profile Builder field.
	$('#wppb-epaa-approve-all').on('click.wprusProfileBuilder', function () {
		$(this).closest('form').find('.wppb-epaa-actions input[type="checkbox"]').prop('checked', true);
	});
	$(document).on('change.wprusProfileBuilder', '.wppb-epaa-actions input[type="checkbox"]', function () {
		var form = $(this).closest('form');
		var selected = choices(form);

		form.find('#wppb-epaa-finish-review').attr('data-wppb-epaa-approve-fields', selected.approved.join(','));
		form.find('#wppb-epaa-approve-all').prop('disabled', selected.rejected.length === 0);
	});

	$.ajaxPrefilter(function (settings) {
		if (typeof settings.data !== 'string') {
			return;
		}

		var fields = new URLSearchParams(settings.data);
		var form = $('#wppb-epaa-finish-review').closest('form');

		if (fields.get('action') !== 'wppb_epaa_approve_values' || !form.length) {
			return;
		}

		var selected = choices(form);

		if (selected.approved.length + selected.rejected.length === 0) {
			return;
		}

		fields.set('fieldIDS', selected.approved.join(','));
		fields.delete('unapprovedIDS');
		fields.delete('unapprovedIDS[]');
		selected.rejected.forEach(function (fieldId) {
			fields.append('unapprovedIDS[]', fieldId);
		});
		settings.data = fields.toString();
	});

	$(document).on('ajaxComplete.wprusProfileBuilder', function (event, xhr, settings) {

		if (typeof settings.data !== 'string' || new URLSearchParams(settings.data).get('action') !== 'wppb_epaa_approve_values') {
			return;
		}

		var fields = new URLSearchParams(settings.data);
		var form = $('.wppb-user-forms.wppb-edit-user');
		var error = xhr.responseJSON && xhr.responseJSON.data;

		form.find('.wprus-email-change-error').remove();

		if (xhr.responseText === 'success') {
			var emailRow = form.find('#email').closest('li');
			var emailField = (emailRow.attr('id') || '').replace('wppb-form-element-', '');

			if (fields.getAll('unapprovedIDS[]').indexOf(emailField) !== -1) {
				window.location.reload();
			}
		}

		if (error && error.code === 'wprus_email_change_rejected') {
			form.css('opacity', '1');
			$('<p class="wppb-error wprus-email-change-error" role="alert"></p>').text(error.message).prependTo(form);
		}
	});
});
