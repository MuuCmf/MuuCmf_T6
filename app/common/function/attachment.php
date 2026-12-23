<?php

use think\facade\Db;
use app\common\model\Attachment;

if (!function_exists('single_image_upload')) {
    /**
     * 单图上传
     * @param  string $name      唯一标示
     * @param  string $video     图片路径
     * @param  bool $input       是否显示输入框
     * @param  string $enforce   是否强制本地上传 auto|local
     * @return [type]            [description]
     */
    function single_image_upload($name, $image, $input = false, $enforce = 'auto')
    {
        $image_path = get_attachment_src($image);
        $upload_picture = '上传图片';
        $delete_picture = '删除';
        $api = (string) url('api/file/upload', ['enforce' => $enforce]);

        $name = preg_replace('/\[.*?\]/', '', $name);
        // 图片路径来自数据库/用户上传，进入 img src、data-id 与 input value 前必须转义
        $image = htmlspecialchars((string)$image, ENT_QUOTES, 'UTF-8');
        $image_path = htmlspecialchars((string)$image_path, ENT_QUOTES, 'UTF-8');
        $html = <<<EOF
        <div class="single-image-upload image-upload controls">
            <div class="upload-img-box">
                <div class="upload-pre-item popup-gallery">
    EOF;
        if (!empty($image)) {
            $html .= <<<EOF
                    <div class="each">
                        <img src="{$image_path}">
                        <div class="text-center opacity"></div>
                        <div data-id="{$image}" class="text-center del_btn">{$delete_picture}</div>
                    </div>
    EOF;
        }
        $html .= <<<EOF
                </div>
            </div>
    EOF;

        if ($input == false) {
            $html .= <<<EOF
            <div class="input-group">
                <input type="hidden" class="form-control attach" data-name="{$name}" name="{$name}" value="{$image}">
                <button id="upload_single_image_{$name}" class="btn btn-default" type="button">{$upload_picture}</button>
            </div>
    EOF;
        } else {
            $html .= <<<EOF
            <div class="input-group">
                <input type="text" class="form-control attach" data-name="{$name}" name="{$name}" value="{$image}">
                <span class="input-group-btn">
                    <button id="upload_single_image_{$name}" class="btn btn-default" type="button">{$upload_picture}</button>
                </span>
            </div>
    EOF;
        }

        $html .= <<<EOF
        </div>
    EOF;

        $html .= <<<EOF
    <script>
        $(function () {
            var uploader_{$name}= WebUploader.create({
                // 选完文件后，是否自动上传。
                auto: true,
                // swf文件路径
                swf: 'Uploader.swf',
                // 文件接收服务端。
                server: "{$api}",
                // 选择文件的按钮。可选。
                // 内部根据当前运行是创建，可能是input元素，也可能是flash.
                pick: {id:'#upload_single_image_{$name}',multiple: false},
                // 只允许选择图片文件
                accept: {
                    title: 'Images',
                    extensions: 'gif,jpg,jpeg,png',
                    mimeTypes: 'image/*'
                }
            });
            uploader_{$name}.on('fileQueued', function (file) {
                uploader_{$name}.upload();
                toast.showLoading();
            });
            /*上传成功**/
            uploader_{$name}.on('uploadSuccess', function (file, data) {
                if (data.code) {
                    $("input[name='{$name}']").val(data.data.attachment);
                    $("input[name='{$name}']").parent().parent().find('.upload-pre-item').html(
                        '<div class="each">' +
                        '<img src="'+ data.data.url+'">' +
                        '<div class="text-center opacity"></div>' +
                        '<div data-id="'+data.data.attachment+'" class="text-center del_btn">{$delete_picture}</div>'+
                        '</div>'
                    );
                } else {
                    toast.error(data.msg);
                    setTimeout(function () {
                        $(this).removeClass('disabled').prop('disabled', false);
                    }, 1500);
                }
                //重启webuploader,可多次上传
                uploader_{$name}.reset();
            });
            //上传完成
            uploader_{$name}.on( 'uploadComplete', function( file ) {
                toast.hideLoading();
            });
            // 发生错误
            uploader_{$name}.on( 'error', function( err ) {
                console.log(err);
                if(err = 'Q_TYPE_DENIED'){
                    toast.error('不支持的文件格式');
                }
                toast.hideLoading();
            });

            //移除图片
            $('.single-image-upload').on('click','.del_btn',function(){
                var id = $(this).data('id');
                manage_image.removeImage($(this),id);
            })

        })
    </script>
    EOF;
        return $html;
    }
}

if (!function_exists('multi_image_upload')) {
    /**
     * 多图上传
     * @param  string $name      唯一标示
     * @param  string $video     图片路径集合
     * @param  string $enforce   是否强制本地上传 auto|local
     * @return [type]            [description]
     */
    function multi_image_upload($name, $images = '', $enforce = 'auto')
    {
        $upload_picture = '上传图片';
        $delete_picture = '删除';
        $picture_exists = '该图片已存在';
        $limit_exceed = '超过图片限制';
        $api = (string) url('api/file/upload', ['enforce' => $enforce]);

        $html = '';
        $html .= '
        <div class="multi-image-upload image-upload controls">
            <input class="attach" type="hidden" name="' . $name . '" value="' . $images . '"/>
            <div class="upload-img-box">
                <div class="upload-pre-item popup-gallery">';
        if (!empty($images)) {
            $aIds = explode(',', $images);
            foreach ($aIds as $aId) {
                $path = get_attachment_src($aId);
                $html .= '
                            <div class="each">
                                <img src="' . $path . '">
                                <div class="text-center opacity"></div>
                                <div data-id="' . $aId . '" class="text-center del_btn">' . $delete_picture . '</div>
                            </div>
                        ';
            }
        }

        $html .= <<<EOF
                </div>
            </div>
            <div class="input-group">
                <button id="upload_multi_image_{$name}" class="btn btn-default" type="button">{$upload_picture}</button>
            </div>
            
        </div>
        EOF;
        $html .= <<<EOF
        <script>
        $(function () {
            var id = "#upload_multi_image_{$name}";
            var limit = parseInt(6);
            var uploader_{$name}= WebUploader.create({
                // 选完文件后，是否自动上传。
                swf: 'Uploader.swf',
                // 文件接收服务端。
                server: "{$api}",
                // 选择文件的按钮。可选。
                // 内部根据当前运行是创建，可能是input元素
                pick: {'id': id, 'multi': true},
                fileNumLimit: limit,
                // 只允许文件。
                accept: {
                    title: 'Images',
                    extensions: 'gif,jpg,jpeg,png',
                    mimeTypes: 'image/*'
                }
            });
            uploader_{$name}.on('fileQueued', function (file) {
                uploader_{$name}.upload();
                toast.showLoading();
            });
            uploader_{$name}.on('uploadFinished', function (file) {
                uploader_{$name}.reset();
            });
            /*上传成功**/
            uploader_{$name}.on('uploadSuccess', function (file, data) {
            if (data.code == 200) {
                var ids = $("input[name='{$name}']").val();
                ids = ids.split(',');
                if( ids.indexOf(data.data.attachment) == -1){
                    var rids = manage_image.upAttachVal('add',data.data.attachment, $("[name='{$name}']"));
                    if(rids.length>limit){
                        toast.error({$limit_exceed});
                        return;
                    }
                    
                    $("input[name='{$name}']").parent().find('.upload-pre-item').append(
                        '<div class="each">'+
                        '<img src="'+ data.data.url+'">'+
                        '<div class="text-center opacity"></div>' +
                        '<div data-id="'+data.data.attachment+'" class="text-center del_btn">{$delete_picture}</div>'+
                        '</div>'
                    );
                }else{
                    toast.error({$picture_exists});
                }
            } else {
                toast.error(data.msg);
            }
            });
            //上传完成
            uploader_{$name}.on( 'uploadComplete', function( file ) {
                toast.hideLoading();
            });

            //移除图片
            $('.multi-image-upload').on('click','.del_btn',function(){
                var id = $(this).data('id');
                manage_image.removeImage($(this),id);
            })
        });
        </script>
    EOF;

        return $html;
    }
}

if (!function_exists('single_audio_upload')) {
    /**
     * 音频上传
     * @param  string $name      唯一标示
     * @param  string $video     音频路径
     * @param  bool $input       是否显示输入框
     * @param  string $enforce   是否强制本地上传 auto|local
     * @return [type]            [description]
     */
    function single_audio_upload($name, $audio, $input = false, $enforce = 'auto')
    {
        $upload = '上传音频';
        // 获取是否启用云点播
        $vod_driver = config('extend.VOD_UPLOAD_DRIVER');
        //html 结构
        $html = <<<EOF
            <div id="upload_single_audio_{$name}" class="single-audio-upload audio-upload controls">
        EOF;

        $html .= <<<EOF
            <div class="progress-box"></div>
        EOF;
        $sign_api = (string) url('api/vod/sign');
        // 写入附件表接口
        $attachment_api = (string) url('api/file/attachment');


        if ($input == false) {
            if ($vod_driver == 'tencent' && $enforce == 'auto') {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="hidden" name="{$name}" value="{$audio}" class="form-control attach" autocomplete="off">
                    <span class="input-group-btn">
                        <button class="btn btn-default" type="button" onclick="showMuuVodAudioDialog(this);" data-api="{$attachment_api}" data-sign-api="{$sign_api}">
                            {$upload}
                        </button>
                    </span>
                </div>
                EOF;
            } else {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="hidden" class="form-control attach" name="{$name}" value="{$audio}">
                    <button class="btn btn-default btn-upload" type="button">
                        {$upload}
                    </button>
                </div>
                EOF;
            }
        } else {
            if ($vod_driver == 'tencent' && $enforce == 'auto') {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="text" name="{$name}" value="{$audio}" class="form-control attach" autocomplete="off">
                    <span class="input-group-btn">
                        <button class="btn btn-default" type="button" onclick="showMuuVodAudioDialog(this);" data-api="{$attachment_api}" data-sign-api="{$sign_api}">
                            {$upload}
                        </button>
                    </span>
                </div>
                EOF;
            } else {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="text" class="form-control attach" name="{$name}" value="{$audio}">
                    <span class="input-group-btn">
                        <button class="btn btn-default btn-upload" type="button">
                            {$upload}
                        </button>
                    </span>
                </div>
                EOF;
            }
        }

        $html .= <<<EOF
            </div>
        EOF;

        if ($vod_driver == 'tencent' && $enforce == 'auto') {
            // 腾讯云点播方式上传
            // 依赖 <script src="https://cdn-go.cn/cdn/vod-js-sdk-v6/latest/vod-js-sdk-v6.js"></script>
            // 只触发一次
            if (!defined('MUU_VOD_AUDIO_MODAL')) {
                $html .= '
                <script src="https://cdn-go.cn/cdn/vod-js-sdk-v6/latest/vod-js-sdk-v6.js"></script>
                <script type="text/javascript">
                    function showMuuVodAudioDialog(elm,options) {
                        $.muu.buildVodUploadModal(elm,"audio");
                    }
                </script>';
                define('MUU_VOD_AUDIO_MODAL', true);
            }
        } else {
            // 本地或云存储的方式上传
            $api = (string) url('api/file/upload', ['enforce' => $enforce]);
            $html .= <<<EOF
            <script>
                $(function () {
                    var uploader_{$name}= WebUploader.create({
                        // 选完文件后，是否自动上传。
                        auto: true,
                        // swf文件路径
                        swf: 'Uploader.swf',
                        // 文件接收服务端。
                        server: "{$api}",
                        // 选择文件的按钮。可选。
                        // 内部根据当前运行是创建，可能是input元素，也可能是flash.
                        pick: {id:'#upload_single_audio_{$name} .btn-upload',multiple: false},
                        // 只允许选择图片文件
                        accept: {
                            title: 'Audio',
                            extensions: 'mp3',
                            mimeTypes: 'audio/x-mpeg'
                        }
                    });
                    uploader_{$name}.on('fileQueued', function (file) {
                        uploader_{$name}.upload();
                    });
                    /*上传成功**/
                    uploader_{$name}.on('uploadSuccess', function (file, data) {
                        if (data.code) {
                            $("#upload_single_audio_{$name} input[name='{$name}']").val(data.data.attachment);
                            $("#upload_single_audio_{$name}").find('.upload-audio-box').html(
                                '<div class="upload-pre-item">'+
                                    '<audio id="audio_play_{$name}" controls="controls">' +
                                        '<source src="'+ data.data.url+'" />' +
                                    '</audio>' +
                                '</div>'
                            );
                        } else {
                            toast.error(data.msg);
                        }
                        //重启webuploader,可多次上传
                        uploader_{$name}.reset();
                    });
                    //进度条
                    uploader_{$name}.on('uploadProgress', function( file,percentage ) {
                        var percentage = percentage; //进度值
                        var box = $('#upload_single_audio_{$name} .progress-box');
                        var percent = box.find('.progress .progress-bar');
                        //显示控制按钮
                        // 避免重复创建
                        if (!percent.length) {
                            var html = '<div class="progress">'+
                            '               <div class="progress-bar" role="progressbar" aria-valuenow="40" aria-valuemin="0" aria-valuemax="100" style="width: 0%">'+
                            '                   <span class="sr-only">0% Complete (success)</span>'+
                            '               </div>'+
                            '            </div>';
                            percent = $(html).appendTo(box).find('.progress-bar');
                        }
                        var progress_val = Math.round(percentage * 100);
                        percent.css('width', progress_val + '%');
                        percent.text(progress_val + '%');
                    }),
                    //上传完成
                    uploader_{$name}.on( 'uploadComplete', function( file ) {
                        //移除进度条
                        $('#upload_single_audio_{$name} .progress-box').html('');
                    });
                    // 发生错误
                    uploader_{$name}.on( 'error', function( err ) {
                        console.log(err);
                        if(err = 'Q_TYPE_DENIED'){
                            toast.error('不支持的文件格式');
                        }
                    });
                });
            </script>
            EOF;
        }

        return $html;
    }
}

if (!function_exists('single_video_upload')) {
    /**
     * 视频上传
     * @param  string $name      唯一标示
     * @param  string $video     视频路径
     * @param  bool $input       是否显示输入框
     * @param  string $enforce   是否强制本地上传 auto|local
     */
    function single_video_upload($name, $video, $input = false, $enforce = 'auto')
    {
        $upload = "上传视频";
        // 获取视频地址
        $video_path = get_attachment_src($video);

        $api = (string) url('api/file/upload', ['enforce' => $enforce]);
        // 获取是否启用云点播
        $vod_driver = config('extend.VOD_UPLOAD_DRIVER');
        // html 结构体
        $html = <<<EOF
        <div id="upload_single_video_{$name}" class="single-video-upload video-upload controls">
        EOF;
        $html .= <<<EOF
            <div class="progress-box"></div>
        EOF;
        $sign_api = (string) url('api/vod/sign');
        // 写入附件表接口
        $attachment_api = (string) url('api/file/attachment');
        // 显示输入框
        if ($input == true) {
            if ($vod_driver == 'tencent' && $enforce == 'auto') {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="text" name="{$name}" value="{$video}" class="form-control attach" autocomplete="off">
                    <span class="input-group-btn">
                        <button class="btn btn-default" type="button" onclick="showMuuVodVideoDialog(this);" data-api="{$attachment_api}" data-sign-api="{$sign_api}">
                            {$upload}
                        </button>
                    </span>
                </div>
                EOF;
            } else {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="text" class="form-control attach" name="{$name}" value="{$video}">
                    <span class="input-group-btn">
                        <button class="btn btn-default btn-upload" type="button">{$upload}</button>
                    </span>
                </div>
                EOF;
            }
        } else {
            // 不显示输入框
            if ($vod_driver == 'tencent' && $enforce == 'auto') {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="hidden" name="{$name}" value="{$video}" class="form-control attach">
                    <span class="input-group-btn">
                        <button class="btn btn-default" type="button" onclick="showMuuVodVideoDialog(this);" data-api="{$attachment_api}" data-sign-api="{$sign_api}">
                            {$upload}
                        </button>
                    </span>
                </div>
                EOF;
            } else {
                $html .= <<<EOF
                <div class="input-group">
                    <input type="hidden" class="form-control attach" name="{$name}" value="{$video}">
                    <button  class="btn btn-default btn-upload" type="button">{$upload}</button>
                </div>
                EOF;
            }
        }
        $html .= <<<EOF
        </div>
        EOF;

        // 脚本部分
        if ($vod_driver == 'tencent' && $enforce == 'auto') {
            // 腾讯云点播方式上传
            // 依赖 <script src="https://cdn-go.cn/cdn/vod-js-sdk-v6/latest/vod-js-sdk-v6.js"></script>

            // 只触发一次
            if (!defined('MUU_VOD_VIDEO_MODAL')) {
                $html .= '
                <script src="https://cdn-go.cn/cdn/vod-js-sdk-v6/latest/vod-js-sdk-v6.js"></script>
                <script type="text/javascript">
                    function showMuuVodVideoDialog(elm,options) {
                        $.muu.buildVodUploadModal(elm,"video");
                    }
                </script>';
                define('MUU_VOD_VIDEO_MODAL', true);
            }
        } else {
            // 本地上传
            $html .= <<<EOF
            <script>
                $(function () {
                    var uploader_{$name}= WebUploader.create({
                        // 选完文件后，是否自动上传。
                        auto: true,
                        // swf文件路径
                        swf: 'Uploader.swf',
                        // 文件接收服务端。
                        server: "{$api}",
                        // 选择文件的按钮。可选。
                        // 内部根据当前运行是创建，可能是input元素，也可能是flash.
                        pick: {id:'#upload_single_video_{$name} .btn-upload',multiple: false},
                        // 只允许选择图片文件
                        accept: {
                            title: 'Video',
                            extensions: 'mp4,m3u8,m4v',
                            mimeTypes: 'video/*'
                        }
                    });
                    uploader_{$name}.on('fileQueued', function (file) {
                        uploader_{$name}.upload();
                    });
                    /*上传成功**/
                    uploader_{$name}.on('uploadSuccess', function (file, data) {
                        if (data.code) {
                            $("#upload_single_video_{$name} input[name='{$name}']").val(data.data.attachment);
                        } else {
                            toast.error(data.msg);
                        }
                        //重启webuploader,可多次上传
                        uploader_{$name}.reset();
                    });
                    //进度条
                    uploader_{$name}.on('uploadProgress', function( file,percentage ) {
                        var percentage = percentage; //进度值
                        var box = $('#upload_single_video_{$name} .progress-box');
                        var percent = box.find('.progress .progress-bar');
                        //显示控制按钮
                        // 避免重复创建
                        if (!percent.length) {
                            var html = '<div class="progress">'+
                            '               <div class="progress-bar" role="progressbar" aria-valuenow="40" aria-valuemin="0" aria-valuemax="100" style="width: 0%">'+
                            '                   <span class="sr-only">0% Complete (success)</span>'+
                            '               </div>'+
                            '            </div>'+
                            '            <strong><span class="progressbar-value">0</span>%</strong>';
                            percent = $(html).appendTo(box).find('.progress-bar');
                        }
                        var progress_val = Math.round(percentage * 100);
                        percent.css('width', progress_val + '%');
                        box.find('.progressbar-value').text(progress_val);
                    }),
                    //上传完成
                    uploader_{$name}.on( 'uploadComplete', function( file ) {
                        //移除进度条
                        $('#upload_single_video_{$name} .progress-box').html('');
                    });
                    // 发生错误
                    uploader_{$name}.on( 'error', function( err ) {
                        //console.log(err);
                        if(err = 'Q_TYPE_DENIED'){
                            toast.error('不支持的文件格式');
                        }
                    });
                    //移除
                    $('.single-video-upload').on('click','.del_btn',function(){
                        $(this).parent().parent().next().find("[name='{$name}']").val('');
                        $(this).parent().remove();
                    })
                })
            </script>
            EOF;
        }

        return $html;
    }
}

if (!function_exists('single_file_upload')) {
    /**
     * 文件上传组件
     * @param  string $name      唯一标示
     * @param  string $audio     音频路径
     * @param  bool $input       是否显示输入框
     * @param  string $enforce   是否强制本地上传 auto|local
     * @return [type]            [description]
     */
    function single_file_upload($name, $file, $input = false, $enforce = 'auto')
    {
        $upload = '上传文件';
        $delete = '删除';
        $api = (string) url('api/file/upload', ['enforce' => $enforce]);
        //兼容name数组形式
        $name = preg_replace('/\[.*?\]/', '', $name);
        $html = <<<EOF
            <div id="upload_single_file_{$name}" class="single-file-upload file-upload controls">
        EOF;

        $html .= '<div class="upload-file-box">';
        if (!empty($file)) {
            $html .= <<<EOF
            <div class="upload-pre-item">
                
            </div>
        EOF;
        }
        $html .= '</div>';
        $html .= '<div class="progress-box"></div>';
        if ($input == false) {
            $html .= <<<EOF
            <div class="input-group">
                <input type="hidden" class="form-control attach" name="{$name}" value="{$file}">
                <button class="btn btn-default btn-upload" type="button">{$upload}</button>
            </div>
            EOF;
        } else {
            $html .= <<<EOF
            <div class="input-group">
                <input type="text" class="form-control attach" data-name="{$name}" name="{$name}" value="{$file}">
                <span class="input-group-btn">
                    <button class="btn btn-default btn-upload" type="button">{$upload}</button>
                </span>
            </div>
    EOF;
        }

        $html .= <<<EOF
        </div>
    EOF;

        $html .= <<<EOF
    <script>
        $(function () {
            var uploader_{$name} = WebUploader.create({
                // 选完文件后，是否自动上传。
                auto: true,
                // swf文件路径
                swf: 'Uploader.swf',
                // 文件接收服务端。
                server: "{$api}",
                // 选择文件的按钮。可选。
                // 内部根据当前运行是创建，可能是input元素，也可能是flash.
                pick: {id:'#upload_single_file_{$name} .btn-upload',multiple: false},
                // 只允许选择文件
                accept: {
                    title: 'file',
                    extensions: 'md,txt,xls,xlsx,docx,doc,ppt,pptx,pdf,zip,rar',
                }
            });
            uploader_{$name}.on('fileQueued', function (file) {
                uploader_{$name}.upload();
                toast.showLoading();
            });
            //进度条
            uploader_{$name}.on('uploadProgress', function( file,percentage ) {
                var percentage = percentage; //进度值
                var box = $('#upload_single_file_{$name} .progress-box');
                var percent = box.find('.progress .progress-bar');
                //显示控制按钮
                // 避免重复创建
                if (!percent.length) {
                    var html = '<div class="progress">'+
                    '               <div class="progress-bar" role="progressbar" aria-valuenow="40" aria-valuemin="0" aria-valuemax="100" style="width: 0%">'+
                    '                   <span class="sr-only">0% Complete (success)</span>'+
                    '               </div>'+
                    '            </div>'+
                    '            <strong><span class="progressbar-value">0</span>%</strong>';
                    percent = $(html).appendTo(box).find('.progress-bar');
                }
                var progress_val = Math.round(percentage * 100);
                percent.css('width', progress_val + '%');
                box.find('.progressbar-value').text(progress_val);
            }),
            /*上传成功**/
            uploader_{$name}.on('uploadSuccess', function (file, data) {
                if (data.code == 200) {
                    $(".input-group .attach[name='{$name}']").val(data.data.attachment);
                } else {
                    toast.error(data.msg);
                }
                //重启webuploader,可多次上传
                uploader_{$name}.reset();
            });
            //上传完成
            uploader_{$name}.on( 'uploadComplete', function( file ) {
                toast.hideLoading();
                //移除进度条
                $('#upload_single_file_{$name} .progress-box').html('');
            });
            // 发生错误
            uploader_{$name}.on( 'error', function( err ) {
                console.log(err);
                if(err = 'Q_TYPE_DENIED'){
                    toast.error('不支持的文件格式');
                }
                toast.hideLoading();
            });
        });
    </script>
    EOF;
        return $html;
    }
}

if (!function_exists('get_thumb_image')) {
    /**通过ID/路径获取到图片的缩略图
     * @param int/string $attachment 图片的ID/路径
     * @param int $width 需要取得的宽
     * @param int $height 需要取得的高
     * @param bool $replace 是否强制替换
     * @return string
     * @auth 大蒙
     */
    function get_thumb_image($attachment, $width = 100, $height = 'auto', $replace = false)
    {
        // 请求级内存缓存：同一请求内相同图片路径只查一次 Attachment 表（详情页多尺寸缩略图场景收益显著）
        static $attach_cache = [];

        if(is_int($attachment)){
            $Attachment = new Attachment();
            $picture = $Attachment->where('attachment','=', $attachment)->find();

            if (empty($picture)) {
                return request()->domain() . '/static/common/images/nopic.png';
            }
            $attach = $Attachment->getThumbImage($picture, $width, $height, $replace);
            if ($attach) {
                return $attach['src'];
            }
            return $attachment;
        }

        if(is_string($attachment)){
            //不存在http://
            $not_http_remote = (strpos($attachment, 'http://') === false);
            //不存在https://
            $not_https_remote = (strpos($attachment, 'https://') === false);

            if ($not_http_remote && $not_https_remote) {
                $Attachment = new Attachment();
                if (array_key_exists($attachment, $attach_cache)) {
                    $picture = $attach_cache[$attachment];
                } else {
                    $picture = $Attachment->where('attachment','=', $attachment)->find();
                    // 空结果同样缓存，避免对不存在的记录反复查询
                    $attach_cache[$attachment] = $picture;
                }

                if (empty($picture)) {
                    return request()->domain() . '/static/common/images/nopic.png';
                }

                $attach = $Attachment->getThumbImage($picture, $width, $height, $replace);
                if ($attach) {
                    return $attach['src'];
                }
            }
        }
        
        return $attachment;
    }
}

if (!function_exists('get_thumb_image_by_driver')) {
    /**
     * 已知存储驱动时获取缩略图（不再回查附件表）
     *
     * 列表中每条记录本身已带 driver 字段，直接传入可省去 get_thumb_image() 里的
     * 反向查询，避免逐行 N+1；driver 为 null 时退回原有实现，保持行为一致。
     *
     * @param string      $attachment 附件路径
     * @param string|null $driver     存储驱动，null 表示未知（内部回查）
     * @param int         $width      宽
     * @param int|string  $height     高
     * @param bool        $replace    是否强制重新生成
     * @return string
     */
    function get_thumb_image_by_driver($attachment, $driver, $width = 100, $height = 'auto', $replace = false)
    {
        if ($driver === null) {
            return get_thumb_image($attachment, $width, $height, $replace);
        }

        if (empty($attachment)) {
            return $attachment;
        }

        // 已是完整 URL，无需处理
        if (strpos($attachment, 'http://') !== false || strpos($attachment, 'https://') !== false) {
            return $attachment;
        }

        $Attachment = new Attachment();
        $thumb = $Attachment->getThumbImage(
            ['attachment' => $attachment, 'driver' => $driver],
            $width,
            $height,
            $replace
        );

        if (is_array($thumb) && !empty($thumb['src'])) {
            return $thumb['src'];
        }

        return $attachment;
    }
}

if (!function_exists('thumb_group')) {
    /**
     * 生成一组缩微图方法
     *
     * @param string      $attachment 附件路径
     * @param int         $width      基准宽（每档按倍数放大）
     * @param int         $height     基准高
     * @param bool        $replace    是否强制重新生成
     * @param array|null  $sizes      需要的倍数档位，默认 1~8（100~800）；传 [1] 只出最小档
     * @param string|null $driver     已知存储驱动，传入可避免回查附件表
     * @return array
     */
    function thumb_group($attachment, $width = 100, $height = 100, $replace = false, $sizes = null, $driver = null)
    {
        $thumb = [];
        $sizes = empty($sizes) ? [1, 2, 3, 4, 5, 6, 7, 8] : (array)$sizes;
        foreach ($sizes as $i) {
            $thumb["thumb_" . $width * $i] = get_thumb_image_by_driver($attachment, $driver, $width * $i, $height * $i, $replace);
        }
        $thumb["origin"] = get_attachment_src($attachment, $driver);

        return $thumb;
    }
}

if (!function_exists('thumb')) {
    /**简写函数，等同于get_thumb_image（）
     * @param $attachment 图片id/路径
     * @param int $width 宽度
     * @param string $height 高度
     * @param int $type 裁剪类型，0居中裁剪
     * @param bool $replace 裁剪
     * @return string
     */
    function thumb($attachment, $width = 100, $height = 'auto', $type = 0, $replace = false)
    {
        return get_thumb_image($attachment, $width, $height, $type, $replace);
    }
}

if (!function_exists('get_pic')) {
    /**
     * 在富文本中获取第一张图
     * @param $str_img
     * @return mixed
     */
    function get_pic($str_img)
    {
        preg_match_all("/<img.*\>/isU", $str_img, $ereg); //正则表达式把图片的整个都获取出来了
        $img = $ereg[0][0]; //图片
        $p = "#src=('|\")(.*)('|\")#isU"; //正则表达式
        preg_match_all($p, $img, $img1);
        $img_path = $img1[2][0]; //获取第一张图片路径
        return $img_path;
    }
}

if (!function_exists('get_attachment_domain')) {
    /**
     * 归一化对象存储访问域名：补协议、去尾部斜杠
     *
     * 后台 OSS 配置项未提示必须带协议，历史配置常填成
     * bucket.oss-cn-xxx.aliyuncs.com 或末尾带 /；直接拼接会得到
     * 相对路径或 //attachment/，导致音视频资源 404。
     */
    function get_attachment_domain($configKey)
    {
        $domain = trim((string)config('extend.' . $configKey));
        if ($domain === '') {
            return '';
        }
        $domain = rtrim($domain, '/');
        if (stripos($domain, 'http://') !== 0 && stripos($domain, 'https://') !== 0) {
            $domain = 'https://' . $domain;
        }
        return $domain;
    }
}

if (!function_exists('get_attachment_src')) {
    /**
     * 附件路径
     *
     * @param string      $attachment 附件路径
     * @param string|null $driver     已知存储驱动；传入后不再回查附件表，
     *                                列表等已带 driver 字段的场景可借此消除 N+1
     * @return mixed
     */
    function get_attachment_src($attachment, $driver = null)
    {
        if (empty($attachment)) {
            return $attachment;
        }

        // 已是完整 URL 直接返回
        if (strpos($attachment, 'http://') !== false || strpos($attachment, 'https://') !== false) {
            return $attachment;
        }

        // 请求级内存缓存：同一请求内同一附件路径只查一次库
        static $driver_cache = [];

        if ($driver === null) {
            if (array_key_exists($attachment, $driver_cache)) {
                $driver = $driver_cache[$attachment];
            } else {
                $driver = (new Attachment())->where('attachment', '=', $attachment)->value('driver');
                $driver_cache[$attachment] = $driver;
            }
        }

        // 附件记录不存在
        if ($driver === null) {
            return $attachment;
        }

        $driver = strtolower($driver);

        // 本地url（含历史拼写 loacal 与空驱动的老数据）
        if ($driver == 'local' || $driver == 'loacal' || $driver == '') {
            return request()->domain() . '/attachment/' . str_replace('//', '/', $attachment); //防止双斜杠的出现
        }
        // 阿里云OSS
        if ($driver == 'oss') {
            return get_attachment_domain('OSS_ALIYUN_BUCKET_DOMAIN') . '/attachment/' . ltrim($attachment, '/');
        }
        // 腾讯云COS
        if ($driver == 'cos') {
            return get_attachment_domain('COS_TENCENT_BUCKET_DOMAIN') . '/attachment/' . ltrim($attachment, '/');
        }

        // 其余驱动（如云点播 tcvod）由业务侧另行拼接地址，保持原有返回 null 的语义
        return null;
    }
}

if (!function_exists('get_attachment_play_src')) {
    /**
     * 音视频播放地址：私有读写 Bucket 下发有时效的 GET 签名地址，
     * 公共读 Bucket / local / 云点播保持 get_attachment_src() 原行为。
     *
     * 仅播放链路使用；图片、缩略图等仍走 get_attachment_src()，
     * 避免给可公开缓存的资源附加每次都变化的签名参数。
     *
     * @param string      $attachment 附件相对路径或完整 URL
     * @param string|null $driver     已知驱动（传入可避免回查附件表）
     * @param int         $expireSec  签名有效期（秒）
     */
    function get_attachment_play_src($attachment, $driver = null, $expireSec = 7200)
    {
        if (empty($attachment)) {
            return $attachment;
        }
        // 完整 URL（VOD 媒资地址 / 历史数据）不属于对象存储对象键
        if (strpos($attachment, 'http://') !== false || strpos($attachment, 'https://') !== false) {
            return get_attachment_src($attachment, $driver);
        }
        if ($driver === null) {
            $driver = (new \app\common\model\Attachment())->where('attachment', '=', $attachment)->value('driver');
        }
        $driver = strtolower((string)$driver);
        $configKey = $driver === 'oss' ? 'OSS_ALIYUN_PRIVATE'
            : ($driver === 'cos' ? 'COS_TENCENT_PRIVATE' : '');

        if ($configKey !== '' && intval(config('extend.' . $configKey)) === 1) {
            $signed = (new \app\common\model\Attachment())->signPlayUrl($driver, $attachment, $expireSec);
            if ($signed !== '') {
                return $signed;
            }
        }
        return get_attachment_src($attachment, $driver === '' ? null : $driver);
    }
}

if (!function_exists('get_attachment_filename')) {
    /**
     * 获取附件文件名
     * 
     * @param mixed $attachment 附件标识（可能是ID或附件对象）
     * @return string 返回附件文件名
     * @throws Exception 如果附件不存在可能抛出异常
     */
    function get_attachment_filename($attachment)
    {
        $Attachment = new Attachment();
        $filename = $Attachment->getFileName($attachment);

        return $filename;
    }
}

if (!function_exists('get_attachment_file_id')) {
    /**
     * 获取附件file_id
     * 
     * @param mixed $attachment 附件标识（ID、路径）
     * @return mixed 返回附件对应的file_id
     */
    function get_attachment_file_id($attachment)
    {
        $Attachment = new Attachment();
        $file_id = $Attachment->getFileID($attachment);

        return $file_id;
    }
}

if (!function_exists('clear_directory')) {

    /**
     * 清空指定目录及其子目录下的所有文件和文件夹
     * 
     * @param string $dir 要清空的目录路径
     * @return void
     * @throws Exception 删除文件或目录时可能抛出异常
     */
    function clear_directory($dir)
    {
        $files = scandir($dir);
        foreach ($files as $file) {
            try {
                if ($file != "." && $file != "..") {
                    $filePath = $dir . "/" . $file;
                    if (is_file($filePath)) {
                        unlink($filePath);
                    } elseif (is_dir($filePath)) {
                        clear_directory($filePath);
                        rmdir($filePath);
                    }
                }
            } catch (Exception $e) {
            }
        }
    }
}
