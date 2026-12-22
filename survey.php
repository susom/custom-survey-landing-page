<?php
namespace Stanford\CustomSurveyLandingPage;
/** @var \Stanford\CustomSurveyLandingPage\CustomSurveyLandingPage $module */

use HtmlPage;

$project_id = (int)($module->getProjectId() ?? 0);

// Handle rate-limited server-side access-code check before sending HTML headers
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'check_code') {
    header('Content-Type: application/json; charset=UTF-8');
    $code = $_POST['code'] ?? '';
    if (!is_string($code) || !preg_match('/^[A-Za-z0-9-]{1,32}$/', $code)) {
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid code format.']);
        exit();
    }

    $limit = $module->consumeRateLimitAttempt($project_id);
    if (!empty($limit['unavailable'])) {
        http_response_code(503);
        header('Retry-After: ' . (int)$limit['retry_after']);
        echo json_encode([
            'status' => 'unavailable',
            'retry_after' => (int)$limit['retry_after'],
            'message' => 'Verification is temporarily unavailable. Please wait and try again.',
        ]);
        exit();
    }
    if (!$limit['allowed']) {
        http_response_code(429);
        header('Retry-After: ' . (int)$limit['retry_after']);
        echo json_encode([
            'status' => 'rate_limited',
            'retry_after' => (int)$limit['retry_after'],
            'message' => 'Too many attempts. Please wait and try again.',
        ]);
        exit();
    }

    $status = $module->verifyAccessCode($code);
    if ($status === 'error') {
        http_response_code(502);
    }
    echo json_encode(['status' => $status]);
    exit();
}

$rate_limit_status = $module->getRateLimitStatus($project_id);
$is_rate_limit_unavailable = !empty($rate_limit_status['unavailable']);
$is_rate_limited = !empty($rate_limit_status['limited']);
$is_blocked = $is_rate_limited || $is_rate_limit_unavailable;
if ($is_rate_limit_unavailable) {
    http_response_code(503);
    header('Retry-After: ' . (int)$rate_limit_status['retry_after']);
} elseif ($is_rate_limited) {
    http_response_code(429);
    header('Retry-After: ' . (int)$rate_limit_status['retry_after']);
}

$HtmlPage = new HtmlPage();
$HtmlPage->PrintHeaderExt();


$title = (string)($module->getProjectSetting('title') ?? '');
$desc = $module->getProjectSetting('desc');
$input_label = $module->getProjectSetting('input-label');
$input_placeholder = $module->getProjectSetting('placeholder');

$img_logo = $module->getAnyImage64("logo");
$img_bg = $module->getAnyImage64("image");
$img_partner_1 = $module->getAnyImage64("partner-1");
$img_partner_2 = $module->getAnyImage64("partner-2");
$img_partner_3 = $module->getAnyImage64("partner-3");
$footerText = (string)($module->getProjectSetting('footer-text') ?? '');

$access_type = (isset($_GET["access"]) && is_string($_GET["access"])) ? $_GET["access"] : 'default';
if (!in_array($access_type, ['default', 'short', 'numeral'], true)) {
    $access_type = 'default';
}
$access_code_length = (int)$module->getAccessCodeLength($access_type);
$query_params = $_GET;
unset($query_params['access']);
$query_string = http_build_query($query_params, '', '&', PHP_QUERY_RFC3986);
$href_base = htmlspecialchars($query_string, ENT_QUOTES, 'UTF-8');
$href_prefix = $href_base !== '' ? $href_base . '&amp;' : '';
// Show the results

?>
<div class="page-wrapper">
        <div class="wrapper wrapper-w580">
            <div class="card card-shadow">
                <div class="card-header text-center">
                    <?php if ($img_logo): ?>
                        <img id="survey-logo" src="<?= htmlspecialchars($img_logo, ENT_QUOTES, 'UTF-8') ?>">
                    <?php elseif($title !== ''): ?>
                        <h2 class="h2 text-center"><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?></h2>
                    <?php endif; ?>
                </div>
                <div class="card-body pt-3 pb-5">
                    <div id="selection-wrap" class="hidden">
                        <div class="row">
                            <div class="col-6">
                                <h4><?=$module->tt("code_selection")?></h4>
                            </div>
                            <div class="col-6 text-right">
                                <i id="btn-close-select-code" style="color:grey; cursor:pointer;" class="mt-1 fa fa-2x fa-times-circle"></i>
                            </div>
                        </div>
                        <div class="list-group mt-3">
                            <a href="?<?= $href_prefix ?>access=default" class="list-group-item list-group-item-action <?php if($access_type != 'short' && $access_type != 'numeral') echo 'disabled' ?>">
                                <?= $module->tt("code_choice_default")?>
                            </a>
                            <a href="?<?= $href_prefix ?>access=short" class="list-group-item list-group-item-action <?php if($access_type == 'short') echo 'disabled' ?> ">
                                <?= $module->tt("code_choice_short")?>
                            </a>
                            <a href="?<?= $href_prefix ?>access=numeral" class="list-group-item list-group-item-action <?php if($access_type == 'numeral') echo 'disabled' ?>">
                                <?=$module->tt("code_choice_numeral")?>
                            </a>
                        </div>
                    </div>
                    <div id="main-wrap" class="form-wrap">
                        <div id="alert-rate-limit" class="alert alert-danger <?php if (!$is_blocked) echo 'hidden'; ?>" role="alert">
                            <i class="fa fa-exclamation-triangle"></i>
                            <span id="alert-rate-limit-text"><?php
                                if ($is_rate_limit_unavailable) {
                                    echo 'Verification is temporarily unavailable. Please wait ' . (int)$rate_limit_status['retry_after'] . ' seconds and try again.';
                                } else {
                                    echo 'Too many attempts. Please wait ' . (int)$rate_limit_status['retry_after'] . ' seconds and try again.';
                                }
                            ?></span>
                        </div>
                        <div id="alert-error" class="alert alert-danger hidden" role="alert">
                            <i class="fa fa-error-circle"></i>
                            <?=$module->tt("alert_error")?>
                        </div>                   
                        <div id="alert-info" class="alert alert-light <?php if ($is_blocked) echo 'hidden'; ?>" role="alert">
                            <i class="fa fa-info-circle"></i>
                            <?=$module->tt("alert_info", $access_code_length)?>                            
                        </div>
                        <div id="alert-ready" class="alert alert-success hidden" role="alert">
                            <i class="fa fa-check-circle"></i>
                            <?=$module->tt("alert_ready")?>
                        </div>
                        <div id="alert-success" class="alert alert-success hidden" role="alert">
                            <i class="fa fa-check-circle"></i>
                            <?=$module->tt("alert_success")?>
                        </div>                        
                        <form name="access-code-form">
                            <div class="row">
                                <div class="col-md-10 offset-md-1">
                                    <div id="access-code-digit-group" class="input-group mb-3">
                                        <?php 

                                        for ($i=1; $i <= $access_code_length; $i++) { 
                                            echo '<input id="access-digit-'.$i.'" data-pos="'.$i.'" size="1" maxLength="1" type="text" class="form-control stacked"'.($is_blocked ? ' disabled' : '').'>';
                                        }
                                        ?>
                                        <!-- input that actually is being submitted -->
                                        <input name="code" id="code" type="hidden">                     
                                    </div>
                                </div>
                            </div>
                            <div class="p-t-15 text-center">
                                <button id="submit-btn" class="btn btn-lg btn-dark" type="submit" disabled>
                                    <span class="not-loading"><?=$module->tt("check_access")?></span>
                                    <span class="connecting hidden"><?=$module->tt("connecting")?></span>
                                    <span class="loading spinner-border hidden" role="status" aria-hidden="true"></span>
                                    <span class="loading hidden"><?=$module->tt("checking")?></span>
                                </button>                        
                            </div>
                            <?php if( !$module->getProjectSetting("hide-code-alternative")): ?>
                            <div class="text-center small mt-2">
                                <span id="btn-open-select-code" style="text-decoration: underline; cursor: pointer;"><?=$module->tt("code_alternative") ?></span>
                            </div>
                            <?php endif; ?>
                        </form>
                        <!-- hidden form to send the actual request for redirect -->
                        <form id="redirect_form" method="POST" action="<?php echo htmlspecialchars(APP_PATH_SURVEY_FULL, ENT_QUOTES, 'UTF-8') ?>">
                            <input name="code" id="code_redirect" type="hidden">
                        </form>
                    </div>
                </div>
                <div class="card-footer">              
                    <div class="row text-center partners d-flex flex-wrap align-items-center">

                        <?php if($img_partner_1): ?>
                            <div class="col">
                                <img id="partner-1" src="<?= htmlspecialchars($img_partner_1, ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        <?php endif; ?>
                        <?php if($img_partner_2): ?>
                            <div class="col">
                                <img id="partner-2" src="<?= htmlspecialchars($img_partner_2, ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        <?php endif; ?>
                        <?php if($img_partner_3): ?>
                            <div class="col">
                                <img id="partner-3" src="<?= htmlspecialchars($img_partner_3, ENT_QUOTES, 'UTF-8') ?>">
                            </div>
                        <?php endif; ?>

                    </div>
                    <div class="row text-center">
                        <div class="col pt-3">
                            <?php if($footerText !== ''): ?>
                                <small class="text-black-50"><?= htmlspecialchars($footerText, ENT_QUOTES, 'UTF-8') ?></small>
                            <?php endif; ?>
                        </div>
                    </div>                          
                </div>                
            </div>
        </div>
    </div>
<script>

    $(function() {
        'use strict';

        // Detect if is IE
        var isIE = !!document.documentMode;

        var inputs = $("#access-code-digit-group").find("input");
        var input_count = inputs.length - 1; // reduced by one hidden input field
        var body = $('body');
        var code_array = [];

        inputs.first().focus();

        //  Automatically go to next input after entering alphanumerical keys
        function goToNextInput(e) {
            
            var key = e.which,
            t = $(e.target),
            sib = t.next('input');

            //  Stop at last element
            if(sib.length == 0) {
                e.preventDefault();
                //console.log("Last element reached");
                return false;
            }

            //  Check if key is alphanumerical
            if (key != 9 && (key < 48 || key > 57) && ( key < 64 || key > 91 ) && (key < 96 || key > 123) ) {
                e.preventDefault();
                return false;
            }
            
            if (!sib || !sib.length) {
                sib = body.find('input').eq(0);
            }

            // ensure only to go next if value has been entered into input
            if(t.val() != "") {                
                sib.select().focus();
            }
        }

        //  Filter for alphanumerical input keys and adjust tabbing & backspace behaviour
        function onKeyDown(e) {

            var key = e.which,
            t = $(e.target),
            pre = t.prev("input");

            /* Delete on tab back */
            if(event.shiftKey && key == 9) {   
                pre.val("");
                return true;
            }

            /* delete on backspace */
            if(key == 8) {
                if(t.val() == "" ) {
                    pre.val("").select();                    
                } 
                else {
                    t.val("");
                }
                t.trigger("input");
                return true;
            }

            if(event.controlKey && key == 86) {
                return true
            }

            if ((key >= 48 && key <= 57) || ( key > 64 && key < 91 ) || (key > 96 && key < 123) ) {
            return true;
            }

            e.preventDefault();
            return false;
        }
        
        function onFocus(e) {
            $(e.target).select();
        }

        function onInput(e) {
            var t,pos, value;
            t = e.target;
            value = t.value;
            pos = t.dataset.pos;
            code_array[pos-1] = value;
            if(value == "") {
                code_array.pop();
            }

            $("#alert-error").hide();
            checkIfValid();
        }

        function onPaste(e) {

            var pastedData;

            // access the clipboard using the api and generate array
            if(isIE) {
                pastedData = window.clipboardData.getData('text')
            } else {
                pastedData = e.originalEvent.clipboardData.getData('text');
            }         
           
            //var pastedArray = Array.from(pastedData);
            var pastedArray = pastedData.split("");
            
            if(pastedArray.length <= input_count) {                
                
                code_array = pastedArray;

                pastedArray.forEach(function(element, index) {
                    var id = index + 1;                
                    $("#access-digit-"+id).val(element);                
                });

                $("input.form-control").last().focus();
                checkIfValid();
            }
        }

        //  Check if all input fields have been entered
        function checkIfValid() {        

            // Count array length without empty elements
            var arrayLengthNotEmpty = code_array.filter(Boolean).length;

            if( arrayLengthNotEmpty == input_count) {
                $("#submit-btn").prop( "disabled", false );
                $("#alert-info").hide();
                $("#alert-ready").fadeIn();
                $("#code").val(code_array.join(""));
                $("#code_redirect").val(code_array.join(""));
            } else {
                $("#submit-btn").prop( "disabled", true );
                $("#alert-ready").hide();
                $("#alert-info").fadeIn();
            }
        }

        function toggleCodeSelection(e){
            $("#main-wrap").toggle();
            $("#selection-wrap").toggle();  
        }

        body.on('click', '#btn-open-select-code', toggleCodeSelection);
        body.on('click', '#btn-close-select-code', toggleCodeSelection);

        //  Event Listeners

        body.on('keyup', 'input', goToNextInput);
        body.on('keydown', 'input', onKeyDown);
        body.on('click', 'input', onFocus);
        body.on('input', 'input', onInput);
        body.on('paste', 'input', onPaste);


        var rateLimitTimer = null;

        function startRateLimitCountdown(seconds, isUnavailable) {
            if (rateLimitTimer !== null) {
                clearInterval(rateLimitTimer);
                rateLimitTimer = null;
            }
            var remaining = parseInt(seconds, 10);
            var prefix = isUnavailable
                ? "Verification is temporarily unavailable. Please wait "
                : "Too many attempts. Please wait ";

            $("#alert-info, #alert-ready, #alert-error").hide();
            $("input.form-control").prop("disabled", true);
            $("#submit-btn").prop("disabled", true);

            if (!remaining || remaining <= 0) {
                var $msg = $("#alert-rate-limit-text").text(
                    isUnavailable
                        ? "Verification is temporarily unavailable. Please wait a moment and reload to try again. "
                        : "Too many attempts. Please wait a moment and reload to try again. "
                );
                $("<button>", {
                    type: "button",
                    "class": "btn btn-link btn-sm p-0 align-baseline",
                    text: "Reload"
                }).on("click", function() { window.location.reload(); }).appendTo($msg);
                $("#alert-rate-limit").fadeIn();
                return;
            }

            $("#alert-rate-limit-text").text(prefix + remaining + " seconds and try again.");
            $("#alert-rate-limit").fadeIn();

            // Count from the clock: a sleeping computer or a background tab skips timer calls.
            var unlockAt = Date.now() + remaining * 1000;
            rateLimitTimer = setInterval(function() {
                remaining = Math.ceil((unlockAt - Date.now()) / 1000);
                if (remaining <= 0) {
                    clearInterval(rateLimitTimer);
                    rateLimitTimer = null;
                    $("#alert-rate-limit").hide();
                    $("input.form-control").prop("disabled", false);
                    checkIfValid();
                    var firstEmpty = $("input.form-control").filter(function() { return $(this).val() === ""; }).first();
                    (firstEmpty.length ? firstEmpty : $("input.form-control").first()).focus();
                } else {
                    $("#alert-rate-limit-text").text(prefix + remaining + " seconds and try again.");
                }
            }, 1000);
        }

        var initialRetryAfter = <?php echo $is_blocked ? (int)$rate_limit_status['retry_after'] : 0; ?>;
        var initialUnavailable = <?php echo $is_rate_limit_unavailable ? 'true' : 'false'; ?>;
        if (<?php echo $is_blocked ? 'true' : 'false'; ?>) {
            startRateLimitCountdown(initialRetryAfter, initialUnavailable);
        }

        $('form[name=access-code-form]').submit(function(e){
            e.preventDefault();

            $("input.form-control").prop("disabled", true);
            $("#submit-btn").prop( "disabled", true );
            $("#alert-ready").hide();
            $("#alert-error").hide();
            $(".not-loading").hide();
            $(".loading").css("display", "inline-block");

            $.ajax({
                type: 'POST',
                cache: false,
                dataType: 'json',
                url: window.location.href,
                data: {
                    action: 'check_code',
                    code: $("#code").val()
                },
                success: function(response) {
                    setTimeout(function() {
                        if (response && response.status === 'valid') {
                            /* Trigger redirect form on success */
                            $("#alert-success").fadeIn();
                            $(".loading").hide();
                            $(".connecting").show();
                            $("#redirect_form").submit();
                        } else if (response && response.status === 'invalid') {
                            /* Reset form if code is not valid */
                            $("#alert-error").fadeIn();
                            $("#alert-info").fadeIn();
                            $("input.form-control").val("").prop("disabled", false);
                            code_array = [];
                            $("input.form-control").first().focus();
                            checkIfValid();
                            $(".loading").hide();
                            $(".not-loading").show();
                        } else if (response && response.status === 'unknown') {
                            // Fallback if survey markup changed (still rate-limited server-side)
                            $("#redirect_form").submit();
                            $(".loading").hide();
                            $(".not-loading").show();
                        } else {
                            $("#alert-error").fadeIn();
                            $("input.form-control").prop("disabled", false);
                            checkIfValid();
                            $(".loading").hide();
                            $(".not-loading").show();
                        }
                    }, 1250); // simulate default loading time for UX
                },
                error: function(xhr) {
                    $(".loading").hide();
                    $(".not-loading").show();
                    if (xhr.status === 429 || xhr.status === 503) {
                        var retry = (xhr.responseJSON && xhr.responseJSON.retry_after) ? parseInt(xhr.responseJSON.retry_after, 10) : 0;
                        if (!retry && typeof xhr.getResponseHeader === 'function') {
                            retry = parseInt(xhr.getResponseHeader('Retry-After'), 10) || 0;
                        }
                        startRateLimitCountdown(retry, xhr.status === 503);
                    } else {
                        $("#alert-error").fadeIn();
                        $("input.form-control").prop("disabled", false);
                        checkIfValid();
                    }
                }
            });        
        });
    })


</script>
<style>

    /* 
    *   Fix default layouts
    *
    */

    body {
        <?php if ($img_bg): ?>
        background: url('<?php echo htmlspecialchars($img_bg, ENT_QUOTES, 'UTF-8') ?>') no-repeat center center fixed;
        <?php endif; ?>
        -webkit-background-size: cover;
        -moz-background-size: cover;
        -o-background-size: cover;
        background-size: cover;
        <?php
            if ($module->getProjectSetting('align-top', $project_id )) {
                echo "background-position: center top;\n";
            }
        ?>
    }

    #pagecontainer{
        background:none;
    }
    
    #container {        
        /* Equalize padding-left */
        padding: 5px 15px 0px 5px;
    }

    button:focus, button:hover {
        outline:0;
    }

    /*
    *   Enhanced Card View
    *   
    */

    .page-wrapper {
        min-height: 100vh;
    }

    .wrapper {
        margin: 0 auto;

    }

    .wrapper-w580 {
        max-width: 580px;
    }

    .card-shadow {
        box-shadow: 0 10px 20px rgba(0,0,0,0.19), 0 6px 6px rgba(0,0,0,0.23);
    }

    .card-header #survey-logo {
        max-width:100%;
        padding:25px;
    }

    .card-body #alert-info {
        border-color: #ecf0f1 !important; /* gets overwritten in style.css */
        background-color: #ecf0f1;
        color: #222222;
    }

    .card-body #alert-ready, .card-body #alert-success {
        color: #155724 !important; /* gets overwritten in style.css  */
        background-color: #d4edda !important; /* gets overwritten in style.css  */
        border-color: #c3e6cb !important; /* gets overwritten in style.css  */
    }

    .card-body #access-code-digit-group input {
        max-width: 6rem;
        font-size: 2.5rem;
        text-align: center;
        line-height: 80px;
        height: 5rem;
        font-family: "Courier New";
    }

    .card-body #access-code-digit-group input:focus {
        background: none;
    }

    .card-body .form-control.stacked {
        padding:0;
    }

    .card-body .form-control:focus {
        outline: 0 !important;
        box-shadow: none;        
    }

    .card-footer .partners img {
        max-width: 150px;
        padding: 5px;
    }

    /*  
    *   Responsive Breakpoints / Media Queries
    *   https://getbootstrap.com/docs/4.5/layout/overview/#responsive-breakpoints
    *
    */
    @media (min-width: 768px) {
        /* Medium devices (tablets, 768px and up) */
        .wrapper {
            padding-top: 50px;
        }
    }
    
    @media (min-width: 992px) {
        /* Large devices (desktops, 992px and up) */
        .wrapper {
            padding-top: 75px;
        }        
    }
    
    @media (min-width: 1200px) {
        /* Extra large devices (large desktops, 1200px and up) */
        .wrapper {
            padding-top: 100px;
        }          
    }

    /*
    * Browser Fixes
    */
    @media all and (-ms-high-contrast: none), (-ms-high-contrast: active) {
        /* IE10+ CSS */
        .card-header {
            max-height: 200px;
        }
    }

    /*
    *   Helpers
    *
    */

    .hidden {
        display: none;
    }

</style>