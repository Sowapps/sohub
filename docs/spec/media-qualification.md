# Media production qualification

[Service need](target/services.md#sv-014-media-production) · [Origin](decisions-2026-12-31.md#creative-work) · [Current service limits](current/services.md)

This is a proposal for study. The numbered sections trace the external brief supplied on 31 December 2026. All links to candidate tools below came with that proposal. Recheck availability, versions, rights and performance before selection. No host inventory, benchmark, download, procurement or installation is implied.

## 1. Purpose

Let authorized people, agents and applications create, inspect, transform and assemble original realistic, stylized, technical or game assets. Return editable elements and application data alongside final media. Reuse SoHub identity, grants, operations and scheduling. A graphical interface, a particular provider or a single production workflow cannot be required. Aim for no additional software or API spend by default. Storage, power and machine time still count. Trials and subscriptions require a separate owner decision.

## 2. Levels of control

| Entry | What must survive |
| --- | --- |
| Simple | Intent, references and the actual defaults used |
| Structured | Explicit model, scene, camera, animation, timeline and effects validated against the installed version |
| Expert | Authorized native projects, scripts, graphs and engine options without an artificial subset imposed by the simple UI |
| Reusable | Versioned recipes, presets, libraries, dependencies and editable projects usable across services |

Report real limits on duration, resolution, complexity, memory, storage, permissions, time and rights. Explain alternatives such as another host, segmentation or a changed profile. Never drop an effect, lower quality or change a requested engine silently. Isolate supplied code and third-party extensions. Expert capability confers no administrative rights or implicit access to credentials, host files, network or container control.

## 3. Distribution and artifacts

Use [host selection and durable jobs](target/services.md#sv-012-extensible-service-offers). Compare processor rendering with an authorized accelerated worker. Advertise hardware encoding separately. Distinguish model availability from engine installation and an idle worker from a worker that fits this job. Preserve the user's interactive capacity.

Pass large outputs by scoped reference. Keep original and derived identities, integrity, size, format, version, provenance, dependencies, permissions, retention and deletion together. Test another authorized agent reopening the source and revising one element after interruption. Refuse an expired grant without losing unrelated work.

## 4. Capability inventory

### 4.1 Images

Create and vary illustrations, realistic scenes, characters, objects and textures. Test size, aspect, seed, negative prompts where supported, multiple references, composition and pose. Cover masking, retouching, background changes, extension, cropping, perspective, rotation, scaling, restoration, color, alpha, compression and conversion. Include sprites, sequences, atlases, seamless tiles and normal, roughness and displacement maps. For a turnaround keep scale and proportions through front, back, profile and three-quarter views, neutral poses and backgrounds. Distinguish an illustrated sheet from separate calibrated views with known orientation and camera data. Never invent calibration.

### 4.2 Three dimensions

Compare direct and staged text, single-image, multi-view and photo or video reconstruction. Preserve distinctions among a surface mesh, textured asset, rigged asset, splat, radiance field and editable scene. Cover procedural and native modeling, transforms, UVs, geometry nodes, material replacement, baking, base color, roughness, metallic, normals, displacement and ambient occlusion. Inspect holes, intersections, topology and normals after cleaning, merging, remeshing, retopology, decimation and generation of detail levels.

Test human and nonhuman skeletons, weights, constraints, inverse and forward kinematics, blend shapes and retargeting. Exercise pose curves, keyframes, cycles, interactions, facial movement, authorized motion sources, lip sync, simulation and camera motion. Assemble scene, lights, set and timeline, then compare draft and final. Check editable scene, GLB/glTF, OBJ, FBX or USD where supported, plus textures, animation and a turntable. Successful export alone cannot establish deformation quality.

### 4.3 Video

Compare text, images, first and last frames, keyframes, references and existing clips. Test pose, depth, masks, motion transfer, authorized portrait animation, interpolation, extension, retakes and variants. Cover multi-track cuts, transitions, cropping, keying, tracking, speed, overlays, captions, titles, chapters, transparency and audio continuity. Test programmable motion graphics with HTML/CSS/JS, React/TypeScript, Canvas, SVG and WebGL where relevant. Keep cinematic 3D as an independent requirement.

Measure stabilization, restoration, denoising, frame interpolation, upscaling and grading. Inspect streams, codec, duration, dimensions, cadence, bitrate, alpha and HDR when supported. Extract, remux and encode image sequences, intermediate masters and delivery files. Test a hybrid path from 3D passes and pose or depth through a localized edit and final composite.

### 4.4 Cinematic quality

Review lens, sensor, aperture, perspective, shutter, framing, focus, bokeh and motion blur. Compare motivated lighting, indirect light, reflections, contact shadows and authorized environment maps. Treat the ambiguous atmospheric example as a hypothesis about fog. Vary density, height, scattering, anisotropy, absorption and volumetric light. Check surface microdetail, refraction, skin, physical response, collision, weight, inertia, timing and secondary motion.

Compare draft and final sampling, bounces, precision, noise, exposure and color management. Preserve depth, mist, normal, motion and object mask passes for compositing, bloom and subject separation. Review geography, scale, costume, palette, shadows, motion direction and identity across cuts. Record artifacts and continuity failures at representative frames and during playback.

### 4.5 Sound

Create original effects, Foley and seamless ambience with material, distance, duration, intensity, spatial perspective, room response and silence. Test optional original music with structure, tempo, loops, transitions and stems only under applicable rights. Keep authorized French and multilingual speech, diction, per-line dialogue, transcription, timing, subtitles and translation separate. Align dubbing, lips and effects to events. Check cuts, fades, equalization, dynamics, noise, levels, separation of supplied tracks, normalization and mastering. Return mix and available stems, WAV or FLAC masters and delivery formats with channels and sample rate. Neither music nor narration is compulsory.

### 4.6 Inspection and reuse

Keep persistent references for sets, characters, meshes, rigs, textures, animation, shots, authorized voices, effects and settings. Compare sheets, frames, thumbnails, turntables, waveforms and metadata before revising one element. Preserve permitted original files, asset and model provenance, usage terms and useful prompts, seeds and settings without guaranteeing identical regeneration.

## 5. Candidate sources

These are research leads. Verify code, weights, codecs, fonts, voices and extensions independently. Labels and version numbers identify candidates in the brief, without certifying availability.

| Study | Candidate references | Qualification focus |
| --- | --- | --- |
| Local foundation | [Blender](https://www.blender.org/), [FFmpeg/ffprobe](https://ffmpeg.org/), [libvips](https://www.libvips.org/), [ImageMagick](https://imagemagick.org/) | Rendering, stream inspection, image conversion, optional acceleration |
| Image workflows | [ComfyUI](https://docs.comfy.org/development/overview), [Diffusers](https://huggingface.co/docs/diffusers/), [FLUX.1 Schnell](https://github.com/black-forest-labs/flux/blob/main/model_cards/FLUX.1-schnell.md), [Qwen-Image](https://github.com/QwenLM/Qwen-Image), [Qwen-Image-Edit](https://huggingface.co/Qwen/Qwen-Image-Edit) | Graphs, checkpoints, encoders, quantization and memory offload |
| Geometry | [Stable Fast 3D](https://github.com/Stability-AI/stable-fast-3d), [TripoSR](https://github.com/VAST-AI-Research/TripoSR), [stabilityai/TripoSR](https://huggingface.co/stabilityai/TripoSR), [TripoSG](https://github.com/VAST-AI-Research/TripoSG), [VAST-AI/TripoSG](https://huggingface.co/VAST-AI/TripoSG), [Pixal3D](https://github.com/TencentARC/Pixal3D), [TencentARC/Pixal3D](https://huggingface.co/TencentARC/Pixal3D), [TRELLIS](https://github.com/microsoft/TRELLIS), [TRELLIS.2](https://github.com/microsoft/TRELLIS.2) | Backends, weights, access restrictions, disk demand and mesh quality |
| Rig and reconstruction | [UniRig](https://github.com/VAST-AI-Research/UniRig), [VAST-AI/UniRig](https://huggingface.co/VAST-AI/UniRig), [SkinTokens](https://github.com/VAST-AI-Research/SkinTokens), [Meshroom](https://github.com/alicevision/Meshroom), [COLMAP](https://colmap.github.io/) | Deformation, export and calibrated photographs |
| Video | [WanGP](https://github.com/DeepBeepMeep/WanGP), [Wan 2.1](https://github.com/Wan-Video/Wan2.1), [Wan 2.2](https://github.com/Wan-Video/Wan2.2), [LTX 2.5](https://huggingface.co/Lightricks/LTX-2.5), [LivePortrait](https://github.com/KlingAIResearch/LivePortrait), [LatentSync](https://github.com/bytedance/LatentSync) | Native workflows, encoders, memory profiles, motion and facial rights |
| Programmatic graphics | [HyperFrames](https://github.com/heygen-com/hyperframes), [Revideo](https://github.com/midrender/revideo), [Remotion](https://www.remotion.dev/docs/license/pricing), [Manim](https://docs.manim.community/) | Browser, fonts, encoding, redistribution and commercial terms |
| Speech | [Kokoro](https://github.com/hexgrad/kokoro), [Piper](https://github.com/OHF-Voice/piper1-gpl), [Whisper](https://github.com/openai/whisper), [whisper.cpp](https://github.com/ggml-org/whisper.cpp) | Language, voice rights, recognition and timing |
| Original audio and processing | [Stable Audio Open](https://huggingface.co/stabilityai/stable-audio-open-1.0), [ACE-Step 1.5](https://github.com/ACE-Music/ACE-Step-1.5), [SoX](https://sox.sourceforge.net/) | Separate models, durations, resources, processing and output rights |

Hold HunyuanVideo 1.5, Hunyuan3D 2.1, MiniMax H3, FramePack, MusicGen, AudioLDM2 and MMAudio pending explicit review of applicable territory, dependencies and professional use. A different mirror or host cannot resolve a rights issue. Review leads include [HunyuanVideo](https://github.com/Tencent-Hunyuan/HunyuanVideo-1.5/blob/main/LICENSE), [Hunyuan3D](https://github.com/NVlabs/SimFoundry/blob/main/third_party_notices/Hunyuan3D-2.1-LICENSE.txt), [MiniMax H3](https://huggingface.co/MiniMaxAI/MiniMax-H3/blob/main/LICENSE), [Pixal3D NOTICE](https://github.com/TencentARC/Pixal3D/blob/master/NOTICE), [Stable Fast 3D](https://github.com/Stability-AI/stable-fast-3d/blob/main/LICENSE.md), [MMAudio weights](https://github.com/hkchengrex/MMAudio/releases), [AudioCraft](https://github.com/facebookresearch/audiocraft), [LTX 2.5](https://huggingface.co/Lightricks/LTX-2.5). Keep free cloud quotas and a client's built-in tools optional.

## 6. Native paths to investigate

- Blender in batch with scene, assets, Python/bpy, optional Rigify, resumable frame sequences, passes and compositor. Consider protected interactive editing separately. See [Blender Python API](https://docs.blender.org/api/current/), [Blender CLI](https://docs.blender.org/manual/en/latest/advanced/command_line/arguments.html), [Cycles volumes](https://docs.blender.org/manual/en/latest/render/cycles/render_settings/volumes.html), [passes](https://docs.blender.org/manual/en/latest/render/layers/passes.html).
- ComfyUI native JSON graphs with separate checkpoints, input media, progress and output retrieval. Review each third-party node before execution. Compare WanGP CLI or MCP profiles, checkpoint selection and asynchronous jobs without transferring authority to the engine queue. See [ComfyUI development](https://docs.comfy.org/development/overview), [WanGP CLI/MCP](https://github.com/deepbeepmeep/WanGP/blob/main/docs/CLI.md).
- FFmpeg filtergraphs behind an authorized runner, simple export presets, independent ffprobe inspection and [HyperFrames rendering](https://github.com/heygen-com/hyperframes/blob/main/docs/guides/rendering.mdx) for coded composition.
- Qualify CPU-only workers and accelerators independently. Verify host drivers, VM passthrough, WSL and container visibility, runtime compatibility and measured workload. Do not infer access from host hardware. See [Microsoft WSL GPU](https://learn.microsoft.com/windows/ai/directml/gpu-cuda-in-wsl), [NVIDIA WSL](https://docs.nvidia.com/cuda/wsl-user-guide/), [Docker GPU](https://docs.docker.com/desktop/features/gpu/).

## 7. Proposed sequence and acceptance

A. Prove a local render and conversion with preview, source, parameters and provenance. Repeat on a second eligible worker. Check isolation, cancellation, recovery and refusal.

B. Compare authorized image and video models using a native workflow and a reference. Measure wall time, peak RAM and video memory, storage, failures and quality. Include an 8 GiB video memory test profile. If nothing fits, report alternatives or defer.

C. Build and reuse an original animated character through reference, mesh inspection, texture, rig, animation, scene and MP4 with editable sources. Compare hardware where available.

D. Synchronize effects and authorized French narration. Deliver master and stems. Compare procedural or appropriately licensed supplied inputs when a model is unsuitable. Later comparisons include advanced reconstruction, facial animation, retopology, reference motion and hybrid effects.

| Trial | Evidence to retain | Failure to catch |
| --- | --- | --- |
| 1. Original realistic shot | 5–10 seconds, moving camera, changed light and fog, source and settings | Only a final file or a silently dropped effect |
| 2. Reusable character | Turnaround, textured mesh, rig and walk in two scenes | Proportion drift or broken deformation |
| 3. Authorized references | Original image and clip with pose or setting change | Identity drift or missing consent |
| 4. Coded motion design | Change one variable and render again | Unrelated changes or missing project |
| 5. Sound | Synchronized effects, ambience, speech, optional original score, mixes with and without score, stems | Clipping, missing tracks or drift |
| 6. Expert round trip | Reopen a volume scene and passes, native graph or advanced filtergraph after simple use | Lost parameters |
| 7. Portability | Same operation on two machines, stopped but startable service and offline worker | Claimed wake without evidence |

Save representative frames, stream reports, sync, readability, artifacts, reference fidelity and qualitative judgments. Compare at least two meaningful configurations where feasible. Test durations and resolutions impose no product ceiling.

## 8. Before proposing installation

Review the [product](../../README.md), [protocol](../protocol/README.md) and [existing register](../governance/v2.md). Compare supported operations with gaps. Inventory authorized nodes, drivers, containers, free storage and services. Mark each capability planned, experimental, qualified or unavailable with evidence. Propose the smallest usable increment, affected files, compatible API and MCP paths, simple and native examples and a reproducible demonstration.

For each selected engine prepare a manifest with exact software and image digests, model source URLs and checksums, versioned terms, dependencies, download and disk sizes, predicted and measured resources, per-node startup, internal ports and grants. Keep engine ports and secrets private. Seek owner decisions for costs, large downloads, uncertain rights, privileged operations or infrastructure changes. Only an approved scope can proceed to implementation and demonstration.
