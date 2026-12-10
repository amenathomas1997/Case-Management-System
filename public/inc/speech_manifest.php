<?php
// The speech files the website's recorder needs to turn speech into text in the browser (4.47.0).
// They are not part of this project: an administrator has the server download them once
// (Administration, AI assistant, Session recording), each checked against the SHA-256 here, and
// the site then serves them to signed-in staff itself (speech_file.php). Staff browsers never
// contact these addresses.
//   - transformers.js 4.3.2 (Hugging Face), Apache-2.0: runs the model.
//   - ONNX Runtime Web 1.31.0-dev.20260914 (Microsoft), MIT: the WebAssembly runtime it loads.
//   - Whisper base.en (OpenAI), MIT, as converted by onnx-community (revision 51eefc0a): the model.
// name => [address, SHA-256, bytes, content type]. A name under "model/" is asked for by the
// library as onnx-community/whisper-base.en/<the rest>.
$npm = 'https://cdn.jsdelivr.net/npm/';
$hf = 'https://huggingface.co/onnx-community/whisper-base.en/resolve/51eefc0af78b103839eda9e7e4f4186acc6517fe/';
return [
    'transformers.min.js' => [$npm . '@huggingface/transformers@4.3.2/dist/transformers.min.js', '8b5a3171f8876bab2b1820a7d65eb87628e3d30bb5ea85b9dd398e76eb34decb', 587917, 'text/javascript; charset=UTF-8'],
    'ort-wasm-simd-threaded.asyncify.mjs' => [$npm . 'onnxruntime-web@1.31.0-dev.20260914-8d85527a0/dist/ort-wasm-simd-threaded.asyncify.mjs', '0966b6105cd936744498aa60df7a22cbd47af3374dbc64a9ab561c08a71e3611', 53057, 'text/javascript; charset=UTF-8'],
    'ort-wasm-simd-threaded.asyncify.wasm' => [$npm . 'onnxruntime-web@1.31.0-dev.20260914-8d85527a0/dist/ort-wasm-simd-threaded.asyncify.wasm', '49871f5a4409519797e127440868a6d1923339d9185907f301a5b2a1d90af082', 26861777, 'application/wasm'],
    'model/config.json' => [$hf . 'config.json', 'c8a0de5ed8a083565a4319db29d0c210fda35b4d6076c2d711cae53ae00f3cb1', 2197, 'application/json'],
    'model/generation_config.json' => [$hf . 'generation_config.json', '3479b1f44a07e41db799e22599222fee5816738036def94a39841cb9cdbb4120', 1556, 'application/json'],
    'model/preprocessor_config.json' => [$hf . 'preprocessor_config.json', 'a6a76d28c93edb273669eb9e0b0636a2bddbb1272c3261e47b7ca6dfdbac1b8d', 339, 'application/json'],
    'model/tokenizer.json' => [$hf . 'tokenizer.json', '5eb60cec1e77aeeb6869a2bb5a8e01a84c3fe5d072d75369343021fe6f5310d0', 2405679, 'application/json'],
    'model/tokenizer_config.json' => [$hf . 'tokenizer_config.json', '93879c3dccdd4b976f709acd85b44778873f30c275e67026f30ca1e4c975230c', 282662, 'application/json'],
    'model/onnx/encoder_model_quantized.onnx' => [$hf . 'onnx/encoder_model_quantized.onnx', '6e8001198c490bbae018c0044f630c2915efb826bad957006ce36152d0ab2a10', 23201320, 'application/octet-stream'],
    'model/onnx/decoder_model_merged_quantized.onnx' => [$hf . 'onnx/decoder_model_merged_quantized.onnx', 'dd4761a3f7add26afda3512abff4706920404c2517e85a9f2ff090b0c0987909', 53692803, 'application/octet-stream'],
];
