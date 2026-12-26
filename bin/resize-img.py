import argparse
from pathlib import Path
from PIL import Image, ImageOps


def batch_resize_images(folder_path, target_size=700, orientation="landscape"):
    valid_extensions = {".jpg", ".jpeg", ".png", ".webp", ".bmp", ".tiff", ".gif"}
    
    folder = Path(folder_path)
    if not folder.is_dir():
        print(f"Error: '{folder_path}' is not a valid directory.")
        return

    processed_count = 0

    for file_path in folder.iterdir():
        if (
            not file_path.is_file()
            or file_path.suffix.lower() not in valid_extensions
            or file_path.name.endswith(".resized.png")
        ):
            continue

        try:
            with Image.open(file_path) as img:
                # Correct orientation based on EXIF data
                img = ImageOps.exif_transpose(img)

                orig_width, orig_height = img.size

                # Calculate dimensions based on orientation
                if orientation == "landscape":
                    target_width = target_size
                    target_height = round(target_size * (orig_height / orig_width))
                else:  # portrait
                    target_height = target_size
                    target_width = round(target_size * (orig_width / orig_height))

                # Resize using high-quality Lanczos resampling
                resized_img = img.resize(
                    (target_width, target_height), Image.Resampling.LANCZOS
                )

                # Construct new filename: original_name.resized.png
                new_filename = f"{file_path.stem}.resized.png"
                output_path = folder / new_filename

                # Save as PNG
                resized_img.save(output_path, format="PNG")
                print(f"Saved: {new_filename} ({target_width}x{target_height})")
                processed_count += 1

        except Exception as e:
            print(f"Failed to process '{file_path.name}': {e}")

    print(f"\nDone! Processed {processed_count} images.")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(
        description="Resize all images in a folder and convert to PNG."
    )
    parser.add_argument(
        "folder",
        type=str,
        help="Path to the folder containing images",
    )
    parser.add_argument(
        "-s", "--size",
        type=int,
        default=700,
        help="Target width (for landscape) or height (for portrait) in pixels (default: 700)",
    )
    parser.add_argument(
        "-o", "--orientation",
        type=str,
        choices=["landscape", "portrait"],
        default="landscape",
        help="Target orientation: 'landscape' sets width, 'portrait' sets height (default: landscape)",
    )

    args = parser.parse_args()
    batch_resize_images(args.folder, target_size=args.size, orientation=args.orientation)
