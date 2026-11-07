#define _CRT_SECURE_NO_WARNINGS
#include <stdio.h>
#include <stdlib.h>
#include <stdint.h>
#include <string.h>
#include "minilzo.h"

/* Standard CRC32 table & function (IEEE 802.3 / Metin2 standard) */
static uint32_t crc32_table[256];
static int crc32_initialized = 0;

static void init_crc32(void)
{
    uint32_t i, j, c;
    for (i = 0; i < 256; i++) {
        c = i;
        for (j = 0; j < 8; j++) {
            if (c & 1)
                c = 0xEDB88320U ^ (c >> 1);
            else
                c = c >> 1;
        }
        crc32_table[i] = c;
    }
    crc32_initialized = 1;
}

static uint32_t calculate_crc32(const unsigned char *data, size_t length)
{
    uint32_t crc = 0xFFFFFFFFU;
    size_t i;
    if (!crc32_initialized)
        init_crc32();
    for (i = 0; i < length; i++) {
        crc = crc32_table[(crc ^ data[i]) & 0xFF] ^ (crc >> 8);
    }
    return crc ^ 0xFFFFFFFFU;
}

static unsigned char *read_entire_file(const char *path, size_t *out_len)
{
    FILE *f = fopen(path, "rb");
    unsigned char *buf;
    size_t len;
    if (!f) return NULL;
    fseek(f, 0, SEEK_END);
    len = (size_t)ftell(f);
    fseek(f, 0, SEEK_SET);
    buf = (unsigned char *)malloc(len ? len : 1);
    if (!buf) {
        fclose(f);
        return NULL;
    }
    if (len > 0 && fread(buf, 1, len, f) != len) {
        free(buf);
        fclose(f);
        return NULL;
    }
    fclose(f);
    *out_len = len;
    return buf;
}

/* Working memory required by lzo1x_1_compress */
static lzo_align_t __LZO_MMODEL wrkmem[((LZO1X_1_MEM_COMPRESS) + (sizeof(lzo_align_t) - 1)) / sizeof(lzo_align_t)];

int main(int argc, char **argv)
{
    lzo_init();

    if (argc < 3) {
        printf("Usage:\n  mt2lz compress <in> <out>\n  mt2lz decompress <in> <out>\n  mt2lz crc32 <in>\n");
        return 1;
    }

    const char *action = argv[1];
    const char *in_path = argv[2];

    if (strcmp(action, "crc32") == 0) {
        size_t len = 0;
        unsigned char *data = read_entire_file(in_path, &len);
        if (!data && len > 0) {
            printf("{\"ok\":false,\"error\":\"cannot_read_input\"}\n");
            return 2;
        }
        uint32_t crc = calculate_crc32(data ? data : (const unsigned char *)"", len);
        free(data);
        printf("{\"ok\":true,\"crc32\":\"%08x\",\"size\":%llu}\n", crc, (unsigned long long)len);
        return 0;
    }

    if (strcmp(action, "compress") == 0) {
        if (argc < 4) {
            printf("{\"ok\":false,\"error\":\"missing_output_path\"}\n");
            return 1;
        }
        const char *out_path = argv[3];
        size_t in_len = 0;
        unsigned char *in_data = read_entire_file(in_path, &in_len);
        if (!in_data && in_len > 0) {
            printf("{\"ok\":false,\"error\":\"cannot_read_input\"}\n");
            return 2;
        }

        uint32_t crc = calculate_crc32(in_data ? in_data : (const unsigned char *)"", in_len);
        lzo_uint out_max_len = in_len + in_len / 16 + 64 + 3;
        unsigned char *out_buf = (unsigned char *)malloc(out_max_len);
        if (!out_buf) {
            free(in_data);
            printf("{\"ok\":false,\"error\":\"out_of_memory\"}\n");
            return 3;
        }

        lzo_uint out_len = 0;
        int r = lzo1x_1_compress(in_data ? in_data : (const unsigned char *)"", (lzo_uint)in_len, out_buf, &out_len, wrkmem);
        if (r != LZO_E_OK) {
            free(in_data);
            free(out_buf);
            printf("{\"ok\":false,\"error\":\"compression_failed\",\"code\":%d}\n", r);
            return 4;
        }

        FILE *fout = fopen(out_path, "wb");
        if (!fout) {
            free(in_data);
            free(out_buf);
            printf("{\"ok\":false,\"error\":\"cannot_open_output\"}\n");
            return 5;
        }

        /* Metin2 .lz format: 4-byte little-endian uncompressed size, then compressed data */
        uint32_t real_size32 = (uint32_t)in_len;
        fwrite(&real_size32, 1, 4, fout);
        if (out_len > 0) {
            fwrite(out_buf, 1, out_len, fout);
        }
        fclose(fout);

        free(in_data);
        free(out_buf);

        printf("{\"ok\":true,\"crc32\":\"%08x\",\"real_size\":%llu,\"lz_size\":%llu}\n",
            crc, (unsigned long long)in_len, (unsigned long long)(out_len + 4));
        return 0;
    }

    if (strcmp(action, "decompress") == 0) {
        if (argc < 4) {
            printf("{\"ok\":false,\"error\":\"missing_output_path\"}\n");
            return 1;
        }
        const char *out_path = argv[3];
        size_t lz_len = 0;
        unsigned char *lz_data = read_entire_file(in_path, &lz_len);
        if (!lz_data || lz_len < 4) {
            free(lz_data);
            printf("{\"ok\":false,\"error\":\"invalid_lz_file\"}\n");
            return 2;
        }

        uint32_t real_size = *(uint32_t *)lz_data;
        unsigned char *dec_buf = (unsigned char *)malloc(real_size ? real_size : 1);
        if (!dec_buf) {
            free(lz_data);
            printf("{\"ok\":false,\"error\":\"out_of_memory\"}\n");
            return 3;
        }

        lzo_uint new_len = (lzo_uint)real_size;
        int r = lzo1x_decompress(lz_data + 4, (lzo_uint)(lz_len - 4), dec_buf, &new_len, NULL);
        if (r != LZO_E_OK || new_len != real_size) {
            free(lz_data);
            free(dec_buf);
            printf("{\"ok\":false,\"error\":\"decompression_failed\",\"code\":%d}\n", r);
            return 4;
        }

        uint32_t crc = calculate_crc32(dec_buf, real_size);
        FILE *fout = fopen(out_path, "wb");
        if (!fout) {
            free(lz_data);
            free(dec_buf);
            printf("{\"ok\":false,\"error\":\"cannot_open_output\"}\n");
            return 5;
        }
        if (real_size > 0) {
            fwrite(dec_buf, 1, real_size, fout);
        }
        fclose(fout);

        free(lz_data);
        free(dec_buf);

        printf("{\"ok\":true,\"crc32\":\"%08x\",\"size\":%llu}\n", crc, (unsigned long long)real_size);
        return 0;
    }

    printf("{\"ok\":false,\"error\":\"unknown_action\"}\n");
    return 1;
}
