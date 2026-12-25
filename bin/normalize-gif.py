import argparse
from pathlib import Path
import cv2
import numpy as np
from PIL import Image, ImageSequence


def extract_gif_frames(gif_path):
  """Extracts RGB frames and frame durations from a GIF."""
  frames = []
  durations = []
  with Image.open(gif_path) as img:
    for frame in ImageSequence.Iterator(img):
      durations.append(frame.info.get("duration", 67))
      rgb = frame.convert("RGB")
      frames.append(np.array(rgb))
  return frames, durations


def compute_lab_stats(frames):
  """Computes the mean and standard deviation of L, A, B channels across all frames."""
  means = []
  stds = []
  for rgb in frames:
    lab = cv2.cvtColor(rgb, cv2.COLOR_RGB2LAB).astype(np.float32)
    m, s = cv2.meanStdDev(lab)
    means.append(m.flatten())
    stds.append(s.flatten())
  return np.mean(means, axis=0), np.mean(stds, axis=0)


def match_lab_stats(
    rgb_frame, src_mean, src_std, target_mean, target_std, strength=1.0
):
  """Adjusts a frame's LAB distribution to match the target statistics."""
  lab = cv2.cvtColor(rgb_frame, cv2.COLOR_RGB2LAB).astype(np.float32)

  safe_src_std = np.where(src_std < 1e-5, 1.0, src_std)
  normalized = (lab - src_mean) / safe_src_std
  matched = (normalized * target_std) + target_mean

  blended = (lab * (1.0 - strength)) + (matched * strength)
  blended = np.clip(blended, 0, 255).astype(np.uint8)

  return cv2.cvtColor(blended, cv2.COLOR_LAB2RGB)


def normalize_folder(
    input_dir, output_dir, reference_path=None, strength=0.85
):
  """Normalizes color and brightness across all GIFs in input_dir."""
  in_path = Path(input_dir).resolve()
  out_path = Path(output_dir).resolve()
  out_path.mkdir(parents=True, exist_ok=True)

  # Find all .gif files case-insensitively, ignoring anything inside output_dir
  gif_files = sorted(
      [
          f
          for f in in_path.iterdir()
          if f.is_file() and f.suffix.lower() == ".gif"
      ]
  )

  if not gif_files:
    raise FileNotFoundError(f"No .gif files found in {in_path}")

  print(f"Found {len(gif_files)} GIF(s) in {in_path}", flush=True)

  # Pass 1: Gather frames and statistics
  gif_data = {}
  all_means = []
  all_stds = []

  for gf in gif_files:
    print(f"Analyzing {gf.name}...", flush=True)
    frames, durations = extract_gif_frames(gf)
    mean, std = compute_lab_stats(frames)
    gif_data[gf] = (frames, durations, mean, std)
    all_means.append(mean)
    all_stds.append(std)

  # Determine target profile
  if reference_path:
    ref_file = Path(reference_path).resolve()
    if not ref_file.exists():
      raise FileNotFoundError(f"Reference GIF not found: {ref_file}")
    print(f"Loading reference GIF: {ref_file.name}", flush=True)
    ref_frames, _ = extract_gif_frames(ref_file)
    target_mean, target_std = compute_lab_stats(ref_frames)
  else:
    target_mean = np.mean(all_means, axis=0)
    target_std = np.mean(all_stds, axis=0)
    print("Using folder-wide average as target profile.", flush=True)

  # Pass 2: Apply matching and save
  for gf, (frames, durations, src_mean, src_std) in gif_data.items():
    adjusted_pil_frames = []
    for frame in frames:
      matched_rgb = match_lab_stats(
          frame, src_mean, src_std, target_mean, target_std, strength=strength
      )
      adjusted_pil_frames.append(Image.fromarray(matched_rgb))

    save_file = out_path / gf.name
    adjusted_pil_frames[0].save(
        save_file,
        save_all=True,
        append_images=adjusted_pil_frames[1:],
        duration=durations,
        loop=0,
        optimize=True,
    )
    print(f"Saved -> {save_file}", flush=True)


def main():
  parser = argparse.ArgumentParser(
      description=(
          "Normalize brightness, contrast, and color across a folder of GIFs."
      )
  )
  parser.add_argument("input_dir", help="Folder containing input .gif files")
  parser.add_argument("output_dir", help="Folder to save normalized .gif files")
  parser.add_argument(
      "--reference",
      default=None,
      help=(
          "Optional path to a specific GIF whose look all others should match"
      ),
  )
  parser.add_argument(
      "--strength",
      type=float,
      default=0.85,
      help=(
          "Blending strength from 0.0 (no change) to 1.0 (full match, default:"
          " 0.85)"
      ),
  )

  args = parser.parse_args()
  normalize_folder(
      input_dir=args.input_dir,
      output_dir=args.output_dir,
      reference_path=args.reference,
      strength=args.strength,
  )


if __name__ == "__main__":
  main()
