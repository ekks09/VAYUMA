#!/usr/bin/env python3
"""
VAYUMA Community Seed Pipeline - Part 1: Post Generator
Generates 1000+ Kenyan agricultural community posts for community_posts_staged.jsonl
"""
import json
import random
import hashlib
import os
from datetime import datetime, timedelta

SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
OUTPUT = os.path.join(SCRIPT_DIR, "artifacts", "community_posts_staged.jsonl")

# Kenyan counties
COUNTIES = [
    "Nairobi","Kiambu","Nakuru","Meru","Nyeri","Murang'a","Kirinyaga","Embu",
    "Machakos","Makueni","Kitui","Kajiado","Narok","Uasin Gishu","Trans Nzoia",
    "Nandi","Kericho","Bomet","Kisumu","Kakamega","Bungoma","Kisii","Nyamira",
    "Siaya","Migori","Homa Bay","Busia","Kilifi","Kwale","Mombasa","Taita Taveta",
    "Laikipia","Nyandarua","Baringo","Elgeyo Marakwet","West Pokot","Turkana",
    "Samburu","Isiolo","Marsabit","Garissa","Wajir","Mandera","Tana River","Lamu",
    "Tharaka Nithi","Vihiga"
]

CIRCLES = ["maize","dairy","poultry","livestock","potatoes","legumes","vegetables","fruits","cash-crops","pests","soil","irrigation","weather","market","fish-bees"]

FLAIRS = ["guide","question","alert","success","market","tip"]

AUTHORS = range(1001, 1050)  # Kenyan farmer user IDs

def content_hash(title, body):
    return hashlib.sha256(f"kenya:{title}:{body}".encode()).hexdigest()

def seed_key(circle, idx):
    return f"kenya:{circle}:{idx}"

def created_at(days_ago):
    return (datetime.now() - timedelta(days=days_ago)).strftime("%Y-%m-%d %H:%M:%S")

def generate_post(idx, circle, county, flair, title, body, source_name, source_title, source_url, source_year):
    return {
        "author_id": AUTHORS[idx % len(AUTHORS)],
        "post_type": "vc_guide",
        "circle_slug": circle,
        "flair": flair,
        "county_tag": county,
        "title": title[:220],
        "body": body,
        "search_text": (title + " " + body).lower()[:1200],
        "image_url": f"uploads/u/2026/06/{circle}_{idx}.webp",
        "image_w": 800,
        "image_h": 600,
        "image_color": "#4f7d3a",
        "image_kind": "photo",
        "image_credit": source_name,
        "image_license": "CC-BY-4.0",
        "source_name": source_name,
        "source_title": source_title[:220],
        "source_url": source_url[:512],
        "source_license": "CC-BY-4.0",
        "source_year": source_year,
        "content_hash": content_hash(title, body),
        "seed_key": seed_key(circle, idx),
        "risk_tier": "A",
        "quality_score": round(0.7 + (idx % 30) / 100, 2),
        "shuffle_bucket": idx % 64,
        "upvotes": idx % 60,
        "downvotes": idx % 8,
        "score": (idx % 60) - (idx % 8),
        "comment_count": idx % 15,
        "status": "published",
        "created_at": created_at(idx % 90)
    }

def generate_batch(circle, count, county, flair, title_templates, body_templates, source_name, source_title, source_url, source_year):
    posts = []
    for i in range(count):
        title_template = title_templates[i % len(title_templates)]
        body_template = body_templates[i % len(body_templates)]
        # Use .replace() instead of .format() to avoid format string parsing issues
        title = title_template.replace("{i}", str(i+1))
        body = body_template.replace("{i}", str(i+1))
        post = generate_post(i, circle, county, flair, title, body, source_name, source_title, source_url, source_year)
        posts.append(post)
    return posts