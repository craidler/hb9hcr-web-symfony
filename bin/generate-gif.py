import argparse
import cv2
import numpy as np
from PIL import Image


def adjust_image(bgr_frame, warmth=0.0, brightness=0.0, gamma=1.0):
  """Adjusts gamma, white balance (warmth), and brightness.

  Args:
      bgr_frame: Input image in OpenCV BGR format.
      warmth (float): Value from -100 (cool/blue) to +100 (warm/amber). 0 =
        neutral.
      brightness (float): Value from -100 (darker) to +100 (brighter). 0 =
        neutral.
      gamma (float): Gamma correction value (> 1.0 brightens midtones, < 1.0
        darkens).
  """
  if warmth == 0 and brightness == 0 and gamma == 1.0:
    return bgr_frame

  # 1. Apply Gamma Correction using a fast lookup table (LUT)
  if gamma != 1.0 and gamma > 0:
    inv_gamma = 1.0 / gamma
    table = np.array(
        [((i / 255.0) ** inv_gamma) * 255 for i in np.arange(0, 256)]
    ).astype("uint8")
    bgr_frame = cv2.LUT(bgr_frame, table)

  if warmth == 0 and brightness == 0:
    return bgr_frame

  # 2. Convert to LAB color space for brightness and warmth
  lab = cv2.cvtColor(bgr_frame, cv2.COLOR_BGR2LAB).astype(np.float32)
  l, a, b = cv2.split(lab)

  # Adjust Brightness (L channel)
  if brightness != 0:
    l_shift = (brightness / 100.0) * 100.0
    l = np.clip(l + l_shift, 0, 255)

  # Adjust Warmth (B and A channels)
  if warmth != 0:
    b_shift = (warmth / 100.0) * 40.0
    b = np.clip(b + b_shift, 0, 255)
    a = np.clip(a + (b_shift * 0.15), 0, 255)

  merged = cv2.merge((l, a, b)).astype(np.uint8)
  return cv2.cvtColor(merged, cv2.COLOR_LAB2BGR)


def crop_square(frame, position="center"):
  """Crops a 1:1 square from the frame based on vertical alignment."""
  h, w, _ = frame.shape
  min_dim = min(h, w)

  start_x = (w - min_dim) // 2

  if position == "top":
    start_y = 0
  elif position == "bottom":
    start_y = h - min_dim
  else:  # "center"
    start_y = (h - min_dim) // 2

  return frame[start_y : start_y + min_dim, start_x : start_x + min_dim]


def mp4_to_gif(
    input_path,
    output_path,
    fps=15,
    size=480,
    warmth=0.0,
    brightness=0.0,
    gamma=1.0,
    offset_ms=0,
    length_ms=None,
    crop_pos="center",
):
  """Converts a segment of an MP4 to a 1:1 cropped GIF with color, gamma, and brightness adjustments."""
  cap = cv2.VideoCapture(input_path)
  if not cap.isOpened():
    raise IOError(f"Cannot open video file: {input_path}")

  orig_fps = cap.get(cv2.CAP_PROP_FPS)
  if orig_fps <= 0:
    orig_fps = 30.0

  if offset_ms > 0:
    cap.set(cv2.CAP_PROP_POS_MSEC, offset_ms)

  end_ms = (offset_ms + length_ms) if length_ms is not None else None
  frame_step = max(1, round(orig_fps / fps))

  frames = []
  frame_idx = 0

  while True:
    ret, frame = cap.read()
    if not ret:
      break

    current_ms = cap.get(cv2.CAP_PROP_POS_MSEC)
    if end_ms is not None and current_ms > end_ms:
      break

    if frame_idx % frame_step == 0:
      # 1. Crop to 1:1
      cropped = crop_square(frame, position=crop_pos)

      # 2. Resize to target resolution
      resized = cv2.resize(
          cropped, (size, size), interpolation=cv2.INTER_AREA
      )

      # 3. Gamma, Warmth & Brightness Adjustment
      adjusted_bgr = adjust_image(
          resized, warmth=warmth, brightness=brightness, gamma=gamma
      )

      # 4. Convert BGR to RGB
      rgb_frame = cv2.cvtColor(adjusted_bgr, cv2.COLOR_BGR2RGB)
      frames.append(Image.fromarray(rgb_frame))

    frame_idx += 1

  cap.release()

  if not frames:
    raise ValueError(
        "No frames were extracted. Check if --offset exceeds video duration."
    )

  # 5. Save as GIF
  duration_ms = int(1000 / fps)
  frames[0].save(
      output_path,
      save_all=True,
      append_images=frames[1:],
      duration=duration_ms,
      loop=0,
      optimize=True,
  )
  print(f"Successfully saved {len(frames)} frames to {output_path}")


def main():
  parser = argparse.ArgumentParser(
      description=(
          "Convert an MP4 segment to a 1:1 GIF with crop alignment, gamma,"
          " warmth, and brightness adjustments."
      )
  )

  # Positional arguments
  parser.add_argument("input", help="Path to the input .mp4 file")
  parser.add_argument("output", help="Path to save the output .gif file")

  # Optional arguments
  parser.add_argument(
      "--fps", type=int, default=15, help="Target frames per second (default: 15)"
  )
  parser.add_argument(
      "--size",
      type=int,
      default=480,
      help="Output width and height in pixels (default: 480)",
  )
  parser.add_argument(
      "--crop",
      choices=["top", "center", "bottom"],
      default="center",
      help="Vertical crop position: top, center, or bottom (default: center)",
  )
  parser.add_argument(
      "--gamma",
      type=float,
      default=1.0,
      help=(
          "Gamma correction (> 1.0 brightens midtones, < 1.0 darkens,"
          " default: 1.0)"
      ),
  )
  parser.add_argument(
      "--white",
      type=float,
      default=0.0,
      help=(
          "White balance warmth from -100 (cool/blue) to +100 (warm/amber)"
          " (default: 0.0)"
      ),
  )
  parser.add_argument(
      "--brightness",
      type=float,
      default=0.0,
      help=(
          "Brightness adjustment from -100 (darker) to +100 (brighter)"
          " (default: 0.0)"
      ),
  )
  parser.add_argument(
      "--offset",
      type=int,
      default=0,
      help="Start offset in milliseconds (default: 0)",
  )
  parser.add_argument(
      "--length",
      type=int,
      default=None,
      help="Duration to convert in milliseconds (default: until end of video)",
  )

  args = parser.parse_args()

  mp4_to_gif(
      input_path=args.input,
      output_path=args.output,
      fps=args.fps,
      size=args.size,
      warmth=args.white,
      brightness=args.brightness,
      gamma=args.gamma,
      offset_ms=args.offset,
      length_ms=args.length,
      crop_pos=args.crop,
  )


if __name__ == "__main__":
  main()
