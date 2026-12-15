"use strict";

(function () {
    var config = window.bannerFormConfig || {};
    var lang = config.lang || {};
    var itemRequest;

    function showError(message) {
        $("#banner-submit-error").text(message).prop("hidden", false).trigger("focus");
    }

    function clearError() {
        $("#banner-submit-error").prop("hidden", true).empty();
    }

    function zoneValue() {
        var value = $("#zone").val();

        return value ? value : "";
    }

    function selectedType() {
        return $('input[name="banner_type"]:checked').val();
    }

    function optionText($select) {
        var value = $select.val();

        if (!value || value === "0") {
            return "";
        }

        return $.trim($select.find("option:selected").first().text());
    }

    function paintFact(key, value) {
        $('[data-preview-fact="' + key + '"]').text(value || lang.notSet);
    }

    function paintLinkFact() {
        var type = selectedType();

        if (type === "store_wise") {
            paintFact("link", optionText($("#store_id")));
            return;
        }

        if (type === "item_wise") {
            paintFact("link", optionText($("#choice_item")));
            return;
        }

        paintFact("link", $.trim($("#default_link").val() || ""));
    }

    function paintTarget() {
        var type = selectedType();

        $("#store_wise").toggle(type === "store_wise");
        $("#item_wise").toggle(type === "item_wise");
        $("#default").toggle(type === "default");

        paintLinkFact();
    }

    function loadItems(selectedId) {
        if (itemRequest) {
            itemRequest.abort();
        }

        var zone = zoneValue();
        var $items = $("#choice_item").empty().prop("disabled", true).trigger("change");

        if (!zone || !config.itemSourceUrl) {
            return;
        }

        var query = { module_id: config.moduleId, zone_id: zone };
        if (selectedId) {
            query.data = [selectedId];
        }

        itemRequest = $.get({
            url: config.itemSourceUrl,
            data: query,
            dataType: "json",
            success: function (data) {
                $items.html(data.options).val(selectedId || null).prop("disabled", false).trigger("change");
            }
        });
    }

    function initSelect2() {
        $(".js-select2-custom").each(function () {
            if ($.HSCore && $.HSCore.components && $.HSCore.components.HSSelect2) {
                $.HSCore.components.HSSelect2.init($(this));
            }
        });

        $(".js-data-example-ajax").select2({
            placeholder: config.ownerPlaceholder,
            ajax: {
                url: config.storeSourceUrl,
                delay: 250,
                data: function (params) {
                    return {
                        q: params.term,
                        page: params.page,
                        zone_ids: [zoneValue()],
                        module_id: config.moduleId,
                        include_addon_providers: 1
                    };
                },
                processResults: function (data) {
                    return { results: data };
                }
            }
        });
    }

    $(function () {
        $("#banner_form").prop("noValidate", true).on("submit", submitBanner);
        initSelect2();
        paintTarget();
        loadItems(config.selectedItemId);

        $("#zone").on("change", function () {
            $("#store_id").val(null).trigger("change");
            paintFact("zone", optionText($(this)));
            loadItems();
            paintLinkFact();
        });

        $('input[name="banner_type"]').on("change", paintTarget);

        $("#store_id, #choice_item").on("change", paintLinkFact);

        $("#default_link").on("input", paintLinkFact);

        $("[data-banner-title]").on("input", function () {
            paintFact("title", $.trim($(this).val()));
        });
    });

    $(document).on("change", "#banner-image", function (event) {
        var file = event.target.files[0];

        if (!file) {
            return;
        }

        var reader = new FileReader();

        reader.onload = function (e) {
            $("#banner-preview").addClass("has-image").find("img").attr("src", e.target.result);
        };

        reader.readAsDataURL(file);
    });

    $(document).on("reset", "#banner_form", function () {
        clearError();
        if (config.isEdit) {
            window.location.reload();
            return;
        }

        window.setTimeout(function () {
            $("#store_id, #choice_item").val(null).trigger("change");
            $("#zone").trigger("change");
            $("#banner-preview").removeClass("has-image").find("img").removeAttr("src");
            paintTarget();
            paintFact("title", "");
        }, 0);
    });

    function submitBanner(event) {
        var fileValidationBlocked = event.isDefaultPrevented();
        event.preventDefault();

        var $form = $(this);
        var $button = $form.find('button[type="submit"]');
        if ($button.prop("disabled")) {
            return;
        }

        clearError();
        var messages = $("#banner-submit-error").data();
        var image = this.elements.image;
        var maxBytes = Number(image.dataset.maxSize) * 1024 * 1024;
        if (!$.trim($("#default_title").val())) {
            showError(messages.title);
            return;
        }
        if (image.required && !image.files.length) {
            showError(messages.image);
            return;
        }
        if (maxBytes > 0 && image.files.length && image.files[0].size > maxBytes) {
            showError(messages.size);
            return;
        }
        if (fileValidationBlocked) {
            showError(image.fileValidator?.errorElement?.textContent || messages.failed);
            return;
        }
        if (!zoneValue()) {
            showError(messages.zone);
            return;
        }

        var type = selectedType();
        if (type === "store_wise" && !$("#store_id").val()) {
            showError(lang.selectStore);
            return;
        }

        if (type === "item_wise" && ($("#choice_item").prop("disabled") || !optionText($("#choice_item")))) {
            showError(lang.selectItem);
            return;
        }

        var form = this;
        var saved = false;

        $button.prop("disabled", true);
        $form.attr("aria-busy", "true");
        $("#loading").show();

        $.ajax({
            url: form.action,
            method: form.method,
            data: new FormData(form),
            dataType: "json",
            contentType: false,
            processData: false,
            success: function (data) {
                if (data && data.errors) {
                    showError(validationMessage(data) || messages.failed);
                    return;
                }

                saved = true;
                toastr.success(config.successMessage);
                setTimeout(function () {
                    window.location.href = config.redirectUrl;
                }, 2000);
            },
            error: function (xhr) {
                if (xhr.status === 401 || xhr.status === 419) {
                    showError(messages.expired);
                } else if (xhr.status === 413) {
                    showError(messages.size);
                } else {
                    showError(validationMessage(xhr.responseJSON) || messages.failed);
                }
            },
            complete: function () {
                $("#loading").hide();
                $form.removeAttr("aria-busy");
                if (!saved) {
                    $button.prop("disabled", false);
                }
            }
        });
    }

    function validationMessage(data) {
        var errors = data && data.errors;
        if (Array.isArray(errors)) {
            return errors.map(function (error) { return error.message; }).join(" ");
        }
        if (errors) {
            return Object.values(errors).flat().join(" ");
        }
    }
})();
