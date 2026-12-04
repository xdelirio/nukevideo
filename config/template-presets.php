<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Template Presets
    |--------------------------------------------------------------------------
    |
    | Pre-built encoding templates that users can adopt into their account.
    | Each preset must pass the same validation as user-created templates.
    |
    | The video codec is set per output (the variants are one codec's ABR ladder,
    | varying only resolution/bitrate); different codecs go in different outputs.
    |
    */

    'hls-h264-multi' => [
        'name' => 'H.264 (HLS + DASH)',
        'description' => 'Multi-bitrate H.264 for HLS and DASH. Maximum device compatibility.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'libx264',
                    'variants' => [
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'crf' => 23,
                            'preset' => 'medium',
                            'video_profile' => 'high',
                            'level' => '4.1',
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '5000k',
                            'bufsize' => '10000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'crf' => 23,
                            'preset' => 'medium',
                            'video_profile' => 'main',
                            'level' => '3.1',
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '2500k',
                            'bufsize' => '5000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 854,
                            'height' => 480,
                            'crf' => 25,
                            'preset' => 'medium',
                            'video_profile' => 'main',
                            'level' => '3.0',
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '1200k',
                            'bufsize' => '2400k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    // The lower rungs pin no pixel format or profile: they follow the source's depth, so an HDR
    // master keeps HDR across the whole ladder instead of tone-mapping all of it for want of one
    // 10-bit rung ({@see \App\Services\CreateVideoStreamsService::tonesMapOutput}).
    'hls-hevc-4k' => [
        'name' => '4K Premium H.265 (HLS + DASH)',
        'description' => '4K HEVC streaming with multiple quality levels and 5.1 surround audio. Keeps HDR from an HDR source.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'libx265',
                    'variants' => [
                        [
                            'width' => 3840,
                            'height' => 2160,
                            'crf' => 22,
                            'preset' => 'slow',
                            'x265_profile' => 'main10',
                            'pixel_format' => 'yuv420p10le',
                            'maxrate' => '12000k',
                            'bufsize' => '24000k',
                            'hevc_tag' => true,
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'crf' => 23,
                            'preset' => 'medium',
                            'maxrate' => '4500k',
                            'bufsize' => '9000k',
                            'hevc_tag' => true,
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'crf' => 25,
                            'preset' => 'medium',
                            'maxrate' => '2000k',
                            'bufsize' => '4000k',
                            'hevc_tag' => true,
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '6', 'audio_bitrate' => '256k'],
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'dash-av1-efficient' => [
        'name' => 'DASH AV1',
        'description' => 'AV1 encoding for maximum compression. Slower to encode but smallest files.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'libsvtav1',
                    'variants' => [
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'svtav1_crf' => 30,
                            'svtav1_preset' => 6,
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '3000k',
                            'bufsize' => '6000k',
                            'gop_size' => 60,
                            'target_vmaf' => 94,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'svtav1_crf' => 32,
                            'svtav1_preset' => 6,
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '1500k',
                            'bufsize' => '3000k',
                            'gop_size' => 60,
                            'target_vmaf' => 93,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'libopus',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'dash-av1-qsv' => [
        'name' => 'DASH AV1 (Intel QSV)',
        'description' => 'Hardware AV1 on Intel Arc for VOD: ICQ quality mode, fixed quality per rung.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'av1_qsv',
                    // ICQ quality mode (the AV1 QSV runtime has no capped-quality mode, so no
                    // maxrate here). The GPU encodes at the same speed on any preset, so veryslow
                    // is free. -extbrc/-look_ahead are forced in ChunkTranscodeService.
                    'variants' => [
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'qsv_global_quality' => 22,
                            'qsv_preset' => 'veryslow',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'qsv_global_quality' => 24,
                            'qsv_preset' => 'veryslow',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 854,
                            'height' => 480,
                            'qsv_global_quality' => 26,
                            'qsv_preset' => 'veryslow',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 640,
                            'height' => 360,
                            'qsv_global_quality' => 28,
                            'qsv_preset' => 'veryslow',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'libopus',
                        'opus_application' => 'audio',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'dash-av1-nvenc' => [
        'name' => 'DASH AV1 (NVIDIA NVENC)',
        'description' => 'Hardware AV1 on NVIDIA (RTX 40 series and newer) for VOD: constant quality, capped per rung.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'av1_nvenc',
                    // Constant-quality VBR with a ceiling: unlike AV1 on QSV, NVENC honours a
                    // maxrate in quality mode, so a grainy scene cannot blow up a rung's bitrate.
                    // Unlike QSV, the preset does cost encode time: p6 is the usual VOD balance.
                    // -b:v 0, -no-scenecut and -forced-idr are added in ChunkTranscodeService.
                    'variants' => [
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'nvenc_cq' => 30,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '4000k',
                            'bufsize' => '8000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'nvenc_cq' => 32,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '2000k',
                            'bufsize' => '4000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 854,
                            'height' => 480,
                            'nvenc_cq' => 34,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '1000k',
                            'bufsize' => '2000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 640,
                            'height' => 360,
                            'nvenc_cq' => 36,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '600k',
                            'bufsize' => '1200k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'libopus',
                        'opus_application' => 'audio',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'hls-h264-qsv' => [
        'name' => 'H.264 (Intel QSV)',
        'description' => 'Hardware H.264 on Intel for HLS and DASH: quality mode capped per rung. Maximum device compatibility.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'h264_qsv',
                    // Quality plus a maxrate is QVBR on h264/hevc QSV: ResolvesRateControl derives
                    // the -b:v target under the cap, without which the driver falls into CQP and
                    // drops both. H.264 always encodes 8-bit 4:2:0 on the GPU, so the ladder plays
                    // anywhere an H.264 one does.
                    'variants' => [
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'qsv_global_quality' => 23,
                            'qsv_preset' => 'slow',
                            'maxrate' => '5000k',
                            'bufsize' => '10000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'qsv_global_quality' => 24,
                            'qsv_preset' => 'slow',
                            'maxrate' => '2500k',
                            'bufsize' => '5000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 854,
                            'height' => 480,
                            'qsv_global_quality' => 25,
                            'qsv_preset' => 'slow',
                            'maxrate' => '1200k',
                            'bufsize' => '2400k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 640,
                            'height' => 360,
                            'qsv_global_quality' => 27,
                            'qsv_preset' => 'slow',
                            'maxrate' => '600k',
                            'bufsize' => '1200k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'hls-h264-nvenc' => [
        'name' => 'H.264 (NVIDIA NVENC)',
        'description' => 'Hardware H.264 on NVIDIA for HLS and DASH: constant quality, capped per rung. Maximum device compatibility.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'h264_nvenc',
                    // Same shape as the AV1 NVENC preset: CQ with a ceiling, p6 as the VOD balance
                    // (the preset costs encode time on NVENC). -b:v 0 is added in ChunkTranscodeService.
                    'variants' => [
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'nvenc_cq' => 23,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '5000k',
                            'bufsize' => '10000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'nvenc_cq' => 24,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '2500k',
                            'bufsize' => '5000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 854,
                            'height' => 480,
                            'nvenc_cq' => 26,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '1200k',
                            'bufsize' => '2400k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 640,
                            'height' => 360,
                            'nvenc_cq' => 28,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '600k',
                            'bufsize' => '1200k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    // HEVC on the GPU follows the source's depth by itself ({@see ChunkTranscodeService::gpuEncodeFormat}),
    // so these ladders pin no pixel format: a 10-bit master stays 10-bit on every rung.
    'hls-hevc-qsv' => [
        'name' => '4K H.265 (Intel QSV)',
        'description' => 'Hardware 4K HEVC on Intel with 5.1 surround audio: quality mode capped per rung.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'hevc_qsv',
                    'variants' => [
                        [
                            'width' => 3840,
                            'height' => 2160,
                            'qsv_global_quality' => 22,
                            'qsv_preset' => 'slow',
                            'maxrate' => '12000k',
                            'bufsize' => '24000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'qsv_global_quality' => 24,
                            'qsv_preset' => 'slow',
                            'maxrate' => '4500k',
                            'bufsize' => '9000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'qsv_global_quality' => 26,
                            'qsv_preset' => 'slow',
                            'maxrate' => '2000k',
                            'bufsize' => '4000k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '6', 'audio_bitrate' => '256k'],
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'hls-hevc-nvenc' => [
        'name' => '4K H.265 (NVIDIA NVENC)',
        'description' => 'Hardware 4K HEVC on NVIDIA with 5.1 surround audio: constant quality, capped per rung.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'hevc_nvenc',
                    'variants' => [
                        [
                            'width' => 3840,
                            'height' => 2160,
                            'nvenc_cq' => 24,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '12000k',
                            'bufsize' => '24000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1920,
                            'height' => 1080,
                            'nvenc_cq' => 26,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '4500k',
                            'bufsize' => '9000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 1280,
                            'height' => 720,
                            'nvenc_cq' => 28,
                            'nvenc_preset' => 'p6',
                            'maxrate' => '2000k',
                            'bufsize' => '4000k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '6', 'audio_bitrate' => '256k'],
                            ['channels' => '2', 'audio_bitrate' => '128k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

    'hls-h264-mobile' => [
        'name' => 'Mobile-First H.264 (HLS + DASH)',
        'description' => 'Optimized for mobile devices with lower resolutions and bandwidth.',
        'category' => 'streaming',
        'query' => [
            'outputs' => [
                [
                    'video_codec' => 'libx264',
                    'variants' => [
                        [
                            'width' => 1280,
                            'height' => 720,
                            'crf' => 23,
                            'preset' => 'fast',
                            'video_profile' => 'main',
                            'level' => '3.1',
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '2000k',
                            'bufsize' => '4000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 854,
                            'height' => 480,
                            'crf' => 25,
                            'preset' => 'fast',
                            'video_profile' => 'baseline',
                            'level' => '3.0',
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '1000k',
                            'bufsize' => '2000k',
                            'gop_size' => 60,
                        ],
                        [
                            'width' => 640,
                            'height' => 360,
                            'crf' => 28,
                            'preset' => 'fast',
                            'video_profile' => 'baseline',
                            'level' => '3.0',
                            'pixel_format' => 'yuv420p',
                            'maxrate' => '600k',
                            'bufsize' => '1200k',
                            'gop_size' => 60,
                        ],
                    ],
                    'audio' => [
                        'audio_codec' => 'aac',
                        'channels' => [
                            ['channels' => '2', 'audio_bitrate' => '96k'],
                        ],
                    ],
                ],
            ],
        ],
    ],

];
