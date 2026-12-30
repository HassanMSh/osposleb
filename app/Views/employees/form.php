<?php
/**
 * @var string $controller_name
 * @var object $person_info
 * @var array  $all_modules
 * @var array  $all_subpermissions
 * @var int    $employee_id
 * @var bool   $keeps_employees
 */
?>

<div id="required_fields_message"><?= lang('Common.fields_required_message') ?></div>
<ul id="error_message_box" class="error_message_box"></ul>

<?= form_open("{$controller_name}/save/{$person_info->person_id}", ['id' => 'employee_form', 'class' => 'form-horizontal']) ?>

    <ul class="nav nav-tabs nav-justified" data-tabs="tabs">
        <li class="active" role="presentation">
            <a data-toggle="tab" href="#employee_basic_info"><?= lang('Employees.basic_information') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_login_info"><?= lang('Employees.login_info') ?></a>
        </li>
        <li role="presentation">
            <a data-toggle="tab" href="#employee_permission_info"><?= lang('Employees.permission_info') ?></a>
        </li>
    </ul>

    <div class="tab-content">
        <div class="tab-pane fade in active" id="employee_basic_info">
            <fieldset>
                <?= view('people/form_basic_info') ?>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_login_info">
            <fieldset>
                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.username'), 'username', ['class' => 'required control-label col-xs-3']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-user"></span></span>
                            <?= form_input([
                                'name'  => 'username',
                                'id'    => 'username',
                                'class' => 'form-control input-sm',
                                'value' => $person_info->username,
                            ]) ?>
                        </div>
                    </div>
                </div>

                <?php $password_label_attributes = $person_info->person_id == '' ? ['class' => 'required'] : []; ?>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.password'), 'password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'password',
                                'id'    => 'password',
                                'class' => 'form-control input-sm',
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.repeat_password'), 'repeat_password', array_merge($password_label_attributes, ['class' => 'control-label col-xs-3'])) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <span class="input-group-addon input-sm"><span class="glyphicon glyphicon-lock"></span></span>
                            <?= form_password([
                                'name'  => 'repeat_password',
                                'id'    => 'repeat_password',
                                'class' => 'form-control input-sm',
                            ]) ?>
                        </div>
                    </div>
                </div>

                <div class="form-group form-group-sm">
                    <?= form_label(lang('Employees.language'), 'language', ['class' => 'control-label col-xs-3']) ?>
                    <div class="col-xs-8">
                        <div class="input-group">
                            <?php
                            $languages = get_languages();
$languages[':']                        = lang('Employees.system_language');
$language_code                         = (string) $person_info->language_code;
$selected_language                     = $language_code === '' ? ':' : "{$language_code}:{$person_info->language}";

// A saved language that is no longer offered stays in the list, so saving keeps it.
if (! array_key_exists($selected_language, $languages)) {
    $languages[$selected_language] = esc($language_code);
}

echo form_dropdown(
    'language',
    $languages,
    $selected_language,
    ['class' => 'form-control input-sm'],
);
?>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>

        <div class="tab-pane" id="employee_permission_info">
            <fieldset>
                <p><?= lang('Employees.permission_desc') ?></p>

                <ul id="permission_list">
                    <?php foreach ($all_modules as $module) { ?>
                        <li>
                            <?= form_checkbox("grant_{$module->module_id}", $module->module_id, $module->grant == 1, 'class="module"') ?>

                            <span class="medium"><?= lang("Module.{$module->module_id}") ?>:</span>
                            <span class="small"><?= lang("Module.{$module->module_id}_desc") ?></span>
                            <?php
foreach ($all_subpermissions as $permission) {
    $exploded_permission = explode('_', $permission->permission_id, 2);
    if ($permission->module_id == $module->module_id) {
        $lang_key  = $module->module_id . '.' . $exploded_permission[1];
        $lang_line = lang(ucfirst($lang_key));
        $lang_line = (lang(ucfirst($lang_key)) == $lang_line) ? ucwords(str_replace('_', ' ', $exploded_permission[1])) : $lang_line;
        if (! empty($lang_line)) {
            ?>
                                        <ul>
                                            <li>
                                                <?= form_checkbox("grant_{$permission->permission_id}", $permission->permission_id, $permission->grant == 1) ?>
                                                <span class="medium"><?= $lang_line ?></span>
                                            </li>
                                        </ul>
                            <?php
        }
    }
}
                        ?>
                        </li>
                    <?php } ?>
                </ul>
            </fieldset>
        </div>
    </div>

<?= form_close() ?>

<script type="text/javascript">
    // Validation and submit handling
    $(document).ready(function() {
        $.validator.setDefaults({
            ignore: []
        });

        var permissionRequiredMessage = <?= json_encode(lang('Employees.permission_required'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        var subpermissionRequiredMessage = <?= json_encode(lang('Employees.subpermission_required'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        var keepsEmployees = <?= json_encode($keeps_employees) ?>;

        $.validator.addMethod('module', function(value, element) {
            var $modules = $('#permission_list input.module');
            var anyPermissionChecked = $('#permission_list input:checked').length > 0;

            if (!anyPermissionChecked) {
                return keepsEmployees || element !== $modules.first().get(0);
            }

            var $module = $(element);
            var $section = $module.parent();
            var hasSubpermissions = $('ul > li > input', $section).length > 0;

            return !hasSubpermissions || !$module.is(':checked') || $('ul > li > input:checked', $section).length > 0;
        }, function(value, element) {
            var anyPermissionChecked = $('#permission_list input:checked').length > 0;

            if (!anyPermissionChecked) {
                return permissionRequiredMessage;
            }

            // The label already ends with a colon.
            var sectionLabel = $('<span>').text($(element).siblings('.medium').first().text()).html();

            return sectionLabel + ' ' + subpermissionRequiredMessage;
        });

        $('ul#permission_list > li > input.module').each(function() {
            var $this = $(this);
            $('ul > li > input,select', $this.parent()).each(function() {
                var $that = $(this);
                var updateInputs = function(checked) {
                    $that.prop('disabled', !checked);
                    !checked && $that.prop('checked', false);
                }
                $this.change(function() {
                    updateInputs($this.is(':checked'));
                });
                updateInputs($this.is(':checked'));
            });
        });

        var $settings = $('#permission_list input[name="grant_config"]');
        var $employees = $('#permission_list input[name="grant_employees"]');
        var $taxes = $('#permission_list input[name="grant_taxes"]');
        var $attributes = $('#permission_list input[name="grant_attributes"]');
        var $office = $('#permission_list input[name="grant_office"]');
        var $settingsOnly = $taxes.add($attributes).add($office);
        var updateAdministrativeGrants = function() {
            if ($settings.is(':checked')) {
                $settingsOnly.filter(':disabled').each(function() {
                    $(this).prop('disabled', false).prop('checked', $(this).data('checkedWithSettings'));
                });
                return;
            }

            $settingsOnly.not(':disabled').each(function() {
                $(this).data('checkedWithSettings', $(this).is(':checked')).prop('disabled', true);
            });
            $taxes.add($attributes).prop('checked', false);
            $office.prop('checked', $employees.is(':checked'));
        };

        $settings.add($employees).change(updateAdministrativeGrants);
        updateAdministrativeGrants();

        $('#employee_form').validate($.extend({
            submitHandler: function(form) {
                $(form).ajaxSubmit({
                    success: function(response) {
                        dialog_support.hide();
                        table_support.handle_submit("<?= esc($controller_name) ?>", response);
                    },
                    dataType: 'json'
                });
            },

            errorLabelContainer: '#error_message_box',

            rules: {
                first_name: 'required',
                last_name: 'required',
                username: {

                    required: true,
                    minlength: 5,
                    remote: '<?= esc("{$controller_name}/checkUsername/{$employee_id}") ?>'
                },
                password: {
                    <?php if ($person_info->person_id == '') { ?>
                        required: true,
                    <?php } ?>
                    minlength: 8
                },
                repeat_password: {
                    equalTo: '#password'
                },
                email: 'email'
            },

            messages: {
                first_name: "<?= lang('Common.first_name_required') ?>",
                last_name: "<?= lang('Common.last_name_required') ?>",
                username: {
                    required: "<?= lang('Employees.username_required') ?>",
                    minlength: "<?= lang('Employees.username_minlength') ?>",
                    remote: "<?= lang('Employees.username_duplicate') ?>"
                },
                password: {
                    <?php if ($person_info->person_id == '') { ?>
                        required: "<?= lang('Employees.password_required') ?>",
                    <?php } ?>
                    minlength: "<?= lang('Employees.password_minlength') ?>"
                },
                repeat_password: {
                    equalTo: "<?= lang('Employees.password_must_match') ?>"
                },
                email: "<?= lang('Common.email_invalid_format') ?>"
            }
        }, form_support.error));
    });
</script>
