#!/usr/bin/env python3
"""
Screenshot specific HTML elements of fully rendered (JavaScript) websites in parallel.

Usage:
    python bota-render.py https://example.com "[data-screenshot]"
    python bota-render.py https://example.com https://example.com "[data-screenshot]" --concurrency 4
"""

import argparse
import asyncio
import os
import sys

from playwright.async_api import async_playwright, TimeoutError as PlaywrightTimeout


async def auto_scroll(page, step=600, pause_ms=150, max_steps=200):
    """Scroll through the page to trigger lazy-loaded content, then return to top."""
    await page.evaluate(
        """async ({step, pause, maxSteps}) => {
            for (let i = 0; i < maxSteps; i++) {
                const before = window.scrollY;
                window.scrollBy(0, step);
                await new Promise(r => setTimeout(r, pause));
                if (window.scrollY === before) break;
            }
            window.scrollTo(0, 0);
        }""",
        {"step": step, "pause": pause_ms, "maxSteps": max_steps},
    )


async def wait_for_images_and_fonts(page, timeout_ms=15000):
    """Wait until all <img> elements are loaded and web fonts are ready."""
    await page.evaluate(
        """async (timeout) => {
            const imgs = Array.from(document.images).filter(i => !i.complete);
            const imgPromises = imgs.map(i => new Promise(res => {
                i.addEventListener('load', res, {once: true});
                i.addEventListener('error', res, {once: true});
            }));
            const fonts = document.fonts ? document.fonts.ready : Promise.resolve();
            await Promise.race([
                Promise.all([...imgPromises, fonts]),
                new Promise(res => setTimeout(res, timeout)),
            ]);
        }""",
        timeout_ms,
    )


async def resolve_output_filename(locator, explicit_output=None, index=0, total=1):
    """Use explicit -o path, or derive filename from the element's data-screenshot attribute."""
    if explicit_output:
        if total == 1:
            return explicit_output
        root, ext = os.path.splitext(explicit_output)
        return f"{root}-{index + 1}{ext or '.png'}"

    attr_val = ((await locator.get_attribute("data-screenshot")) or "").strip()
    if not attr_val:
        return "element.png" if index == 0 else f"element-{index + 1}.png"

    # Prevent path traversal from attribute values
    filename = os.path.basename(attr_val)
    if not filename:
        return "element.png" if index == 0 else f"element-{index + 1}.png"

    # Append .png if no image extension is specified
    if not filename.lower().endswith((".png", ".jpg", ".jpeg", ".webp")):
        filename = f"{filename}.png"

    return filename


async def render_single_url(
    semaphore,
    context,
    url,
    selector,
    output=None,
    timeout=30000,
    delay=500,
    scroll=True,
    omit_background=False,
    hide=None,
):
    async with semaphore:
        page = await context.new_page()
        saved_files = []
        try:
            await page.goto(url, wait_until="load", timeout=timeout)
            try:
                await page.wait_for_load_state("networkidle", timeout=timeout)
            except PlaywrightTimeout:
                print(f"Warning: network never became idle on {url}, continuing anyway.", file=sys.stderr)

            locators = page.locator(selector)
            await locators.first.wait_for(state="visible", timeout=timeout)

            if scroll:
                await auto_scroll(page)
            await wait_for_images_and_fonts(page)

            if hide:
                for sel in hide:
                    await page.add_style_tag(content=f"{sel} {{ display: none !important; }}")

            if delay:
                await page.wait_for_timeout(delay)

            count = await locators.count()
            for i in range(count):
                el = locators.nth(i)
                await el.wait_for(state="visible", timeout=timeout)
                resolved_output = await resolve_output_filename(el, output, index=i, total=count)
                await el.scroll_into_view_if_needed()
                await el.screenshot(
                    path=resolved_output,
                    omit_background=omit_background,
                    animations="disabled",
                )
                saved_files.append(resolved_output)

            for path in saved_files:
                print(f"Saved: {path}", flush=True)
            return True

        except PlaywrightTimeout:
            print(f"Timeout: element '{selector}' not found/visible on {url}", file=sys.stderr)
            return False
        except Exception as exc:
            print(f"Error rendering {url}: {exc}", file=sys.stderr)
            return False
        finally:
            await page.close()


async def screenshot_urls(
    urls,
    selector,
    output=None,
    concurrency=4,
    width=1440,
    height=900,
    scale=1.0,
    timeout=30000,
    delay=500,
    scroll=True,
    omit_background=False,
    headless=True,
    user_agent=None,
    hide=None,
):
    semaphore = asyncio.Semaphore(max(1, concurrency))

    async with async_playwright() as p:
        browser = await p.chromium.launch(headless=headless)
        context = await browser.new_context(
            viewport={"width": width, "height": height},
            device_scale_factor=scale,
            user_agent=user_agent,
        )

        tasks = [
            render_single_url(
                semaphore=semaphore,
                context=context,
                url=url,
                selector=selector,
                output=output if len(urls) == 1 else None,
                timeout=timeout,
                delay=delay,
                scroll=scroll,
                omit_background=omit_background,
                hide=hide,
            )
            for url in urls
        ]

        results = await asyncio.gather(*tasks)
        await browser.close()

    return all(results)


def main():
    ap = argparse.ArgumentParser(description="Screenshot specific elements of rendered websites.")
    ap.add_argument("urls", nargs="+", help="One or more page URLs")
    ap.add_argument("selector", help="CSS selector (or Playwright selector, e.g. '[data-screenshot]')")
    ap.add_argument(
        "-o",
        "--output",
        default=None,
        help="Output file (single URL only; defaults to element's data-screenshot attribute)",
    )
    ap.add_argument("-c", "--concurrency", type=int, default=4, help="Max parallel pages (default: 4)")
    ap.add_argument("--width", type=int, default=1440, help="Viewport width")
    ap.add_argument("--height", type=int, default=900, help="Viewport height")
    ap.add_argument("--scale", type=float, default=1.0, help="Device scale factor (2 = retina)")
    ap.add_argument("--timeout", type=int, default=30000, help="Timeout in ms")
    ap.add_argument("--delay", type=int, default=500, help="Extra wait in ms before screenshot")
    ap.add_argument("--no-scroll", action="store_true", help="Skip auto-scroll for lazy loading")
    ap.add_argument("--transparent", action="store_true", help="Transparent background (PNG)")
    ap.add_argument("--headed", action="store_true", help="Show the browser window")
    ap.add_argument("--user-agent", default=None, help="Custom User-Agent")
    ap.add_argument("--hide", action="append", help="CSS selector to hide (repeatable)")
    args = ap.parse_args()

    success = asyncio.run(
        screenshot_urls(
            urls=args.urls,
            selector=args.selector,
            output=args.output,
            concurrency=args.concurrency,
            width=args.width,
            height=args.height,
            scale=args.scale,
            timeout=args.timeout,
            delay=args.delay,
            scroll=not args.no_scroll,
            omit_background=args.transparent,
            headless=not args.headed,
            user_agent=args.user_agent,
            hide=args.hide,
        )
    )

    if not success:
        sys.exit(1)


if __name__ == "__main__":
    main()
